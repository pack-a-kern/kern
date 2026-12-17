#!/bin/sh
# Move an installation made from a release's files to another release. Usage: scripts/update.sh 1.4.0
# (or `make update VERSION=1.4.0`, which is this).
#
# Two halves, and the second is always the new release's own:
#
#   1. Fetch ghcr.io/<owner>/kern-install:<version>, the release's files (docker/install/Dockerfile),
#      and check CI's signature on it with the verifier THIS release brought — the one already trusted
#      — before a single file is copied out. Then put each file in place and hand over to the new
#      release's copy of this script.
#   2. As the new release: pull its images and check theirs, record the version, migrate, recreate.
#
# Nothing changes if either signature check fails. The installation's own files are never touched:
# apps/api/.env, docker/caddy/certs/ and docker/tls/trusted/ hold what the installer wrote there, and
# the release ships those folders empty. The one change made to apps/api/.env: a variable the new release's
# templates set and the file does not mention is added, at the release's default (add_missing_env).
#
# A clone that builds its own images has no RELEASE file and is moved the git way (git pull, make
# build, make up); this says so rather than guessing.

set -eu

ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)"
cd "$ROOT"

ENV_FILE=apps/api/.env
# set_env KEY VALUE
# shellcheck source=scripts/env-file.sh
. scripts/env-file.sh
# registry_pull IMAGES COMMAND...
# shellcheck source=scripts/registry.sh
. scripts/registry.sh

die() {
    printf '%s\n' "$1" >&2
    exit 1
}

release_value() {
    env_value "$1" RELEASE
}

VERSION="${1:-}"
PHASE="${2:-fetch}"

printf '%s' "$VERSION" | grep -Eq '^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$' \
    || die 'Usage: make update VERSION=1.4.0'
[ -f RELEASE ] \
    || die 'There is no RELEASE file here, so this installation was not made from a release: it builds its own images. Move it with git pull, make build, make up.'
[ -f "$ENV_FILE" ] || die "$ENV_FILE is missing — this folder was never installed (make install)."
[ -n "$(env_value COMPOSE_FILE)" ] \
    || die "$ENV_FILE has no COMPOSE_FILE line, so compose would start a stack with no database. Copy the line from a backup of it."

IMAGES="$(release_value KERN_IMAGES)"
SIGNER="$(release_value KERN_IMAGES_SIGNER)"
if [ -z "$IMAGES" ] || [ -z "$SIGNER" ]; then
    die 'RELEASE names no registry or signer. Copy it again from the release this installation came from.'
fi

if [ "$PHASE" = fetch ]; then
    BUNDLE="$IMAGES/kern-install:$VERSION"
    printf '── Fetching the files of release %s\n' "$VERSION"
    registry_pull "$IMAGES" docker pull --quiet "$BUNDLE" >/dev/null

    printf '── Checking they were signed by the CI that built them\n'
    KERN_IMAGES="$IMAGES" KERN_IMAGES_SIGNER="$SIGNER" KERN_VERSION="$VERSION" scripts/verify-images.sh "$BUNDLE"

    # Copied out by the digest that was checked, never the tag, which can move in between.
    DIGEST="$(docker image inspect --format '{{range .RepoDigests}}{{println .}}{{end}}' "$BUNDLE" \
        | grep -F "$IMAGES/kern-install@" | head -n 1)"
    [ -n "$DIGEST" ] || die "$BUNDLE has no registry digest to copy from."

    STAGE="$(mktemp -d "$ROOT/.release.XXXXXX")"
    trap 'rm -rf "$STAGE"' EXIT
    # Created, never started: the image has no program to start. `x` is only there because `create`
    # wants a command.
    CONTAINER="$(docker create "$DIGEST" x)"
    docker cp "$CONTAINER:/kern/." "$STAGE" >/dev/null
    docker rm "$CONTAINER" >/dev/null

    [ "$(env_value KERN_VERSION "$STAGE/RELEASE")" = "$VERSION" ] \
        || die "The files fetched say they are not release $VERSION. Nothing was changed."

    # Each file renamed into place, so a script that is running — this one included — keeps reading
    # the copy it started with. Folders are created; nothing already here is deleted.
    (cd "$STAGE" && find . -type d) | while IFS= read -r folder; do
        mkdir -p "$folder"
    done
    (cd "$STAGE" && find . ! -type d) | while IFS= read -r file; do
        mv -f "$STAGE/$file" "$file"
    done
    printf '   the files of release %s are in place\n' "$VERSION"
    # `exec` replaces this process, so the trap would never run.
    rm -rf "$STAGE"
    trap - EXIT

    # The rest is the new release's to do: its compose files, its verifier, its migrations.
    exec scripts/update.sh "$VERSION" images
fi

[ "$PHASE" = images ] || die "Unknown step [$PHASE]."

printf '── Pulling the images of release %s\n' "$VERSION"
registry_pull "$IMAGES" env KERN_VERSION="$VERSION" docker compose pull

printf '── Checking each image was signed by the CI that built it\n'
# Before the environment file names the new version: a release that fails leaves the old one running.
KERN_VERSION="$VERSION" scripts/verify-images.sh

# The workspaces (ADR 0034) are read at boot, with no default. An installation older than them ran TaxOS, and the
# company register too where COMPANIES_ENABLED=true: the same, named the new way, and the old switch removed — Kern
# does not read it, and the templates below put it back as a fresh installation has it, false.
if ! grep -q '^KERN_WORKSPACES=' "$ENV_FILE"; then
    if grep -q '^COMPANIES_ENABLED=true$' "$ENV_FILE"; then set_env KERN_WORKSPACES taxos,companies; else set_env KERN_WORKSPACES taxos; fi
    unset_env COMPANIES_ENABLED
fi

# A release reads its settings with no defaults in code, so a variable it added stops it at boot until the file
# has it. Added from this release's own templates — the list its RELEASE file names, not whatever older releases
# left in packages/ — at their defaults; nothing already in the file is changed. After the workspaces above: they
# read the old switch, and would read the default instead. A credential arrives as the templates ship it, empty:
# the feature off, or the release refused at boot — never a value anyone else could know. Never added: what the
# installer chose for this installation (the compose files, where its images come from), where a template's
# development default would be wrong; the installer always writes those, and the check above stops without them.
TEMPLATES="$(release_value KERN_ENV_TEMPLATES)"
[ -n "$TEMPLATES" ] || die 'RELEASE names no settings templates. Copy it again from the release this installation came from.'
# shellcheck disable=SC2086 # a list of paths with no spaces, written by docker/install/Dockerfile.
added="$(add_missing_env "$VERSION" 'COMPOSE_FILE KERN_IMAGES KERN_IMAGES_SIGNER KERN_VERSION' $TEMPLATES)" \
    || die "$ENV_FILE could not be given the settings new in release $VERSION; nothing else was changed."
if [ -n "$added" ]; then
    printf '   %s gained the settings new in release %s, at their defaults:\n' "$ENV_FILE" "$VERSION"
    printf '%s\n' "$added" | sed 's/^/     /'
fi

# After the settings above, which may only now have added the database's limit at its default.
sized="$(size_postgres_for_workspaces)" || die "$ENV_FILE could not be given the database memory Companies needs."
[ -z "$sized" ] || printf '   %s\n' "$sized"

# Last: the file names the new release only once everything it needs is in it.
set_env KERN_VERSION "$VERSION"

# Behind the router (ADR 0035): its pinned image and configuration follow this release too, before the edge is
# recreated on the network it provides. Every other installation behind it keeps being served while it reloads.
case ":$(env_value COMPOSE_FILE):" in
    *:compose.services/edge-router.yaml:*)
        printf '── Bringing the router to release %s\n' "$VERSION"
        scripts/router.sh up
        ;;
esac

printf '── Migrating and starting release %s\n' "$VERSION"
docker compose run --rm -T migrate
docker compose up -d --no-build --remove-orphans --wait
docker compose exec -T app php artisan kern:access:sync
# A release can add a disk, and a bucket nothing created is an upload that fails with no reason given.
docker compose exec -T app php artisan storage:buckets --create
docker compose exec -T app php artisan kern:health
