# shellcheck shell=sh
# Pulling a release from its registry, and saying in words what a failed pull means. Sourced by
# scripts/install.sh and scripts/update.sh, which both pull.
#
# Docker reports a refused pull as `error from registry: denied` and stops there. Usually the packages
# are private and this server is not signed in to the registry: never, as another user (each user has
# their own Docker sign-in, so `sudo make` and `make` differ), or with a token that has expired.
#
# registry_pull IMAGES COMMAND...
#   Runs COMMAND (a `docker pull` or `docker compose pull`) exactly as it would run on its own — its
#   progress on the terminal, its warnings, its own redirections — and on failure says why and what to
#   do, then exits 1. IMAGES is the release's registry path (ghcr.io/<owner>), as RELEASE and the
#   environment file name it. A variable COMMAND needs goes inside it (`env KERN_VERSION=… docker …`):
#   an assignment written before a shell function does not reach the commands it runs under every sh.
registry_pull() {
    registry_images="$1"
    shift

    if "$@"; then
        return 0
    fi

    # Asked again for the reason, kept this time: the first try kept nothing, so that it could run as it
    # always has. A refusal, a missing release or a stopped Docker answers at once, so the second ask is
    # quick. Nothing is written to disk.
    registry_log="$("$@" 2>&1 || true)"
    # Docker's last line, quoted — with anything that is not printable taken out: it is a registry's (or
    # a proxy's) words, and a terminal acts on escape sequences.
    registry_said="$(printf '%s\n' "$registry_log" | grep -v '^[[:space:]]*$' | tail -n 1 | tr -cd '[:print:]')"

    {
        printf '\nDocker: %s\n' "$registry_said"
        registry_explain "$(printf '%s\n' "$registry_log" | registry_reason)" "${registry_images%%/*}" "$registry_images"
    } >&2
    exit 1
}

# registry_reason < LOG — daemon, missing, refused or other, from Docker's own words for each. The daemon
# first: its "permission denied" is this machine's Docker socket, not the registry. A missing release only
# in the registry's own words for it, so a stray "not found" from elsewhere is not taken for one.
registry_reason() {
    registry_text="$(cat)"
    if printf '%s' "$registry_text" | grep -Eiq 'docker daemon socket|docker\.sock|cannot connect to the docker daemon'; then
        printf 'daemon'
    elif printf '%s' "$registry_text" | grep -Eiq 'manifest unknown|no such manifest|manifest for [^ ]+ not found'; then
        printf 'missing'
    elif printf '%s' "$registry_text" | grep -Eiq 'denied|unauthorized|authentication required|403 forbidden'; then
        printf 'refused'
    else
        printf 'other'
    fi
}

# registry_explain REASON HOST IMAGES
registry_explain() {
    case "$1" in
        daemon)
            cat <<EOF

Docker itself is not reachable as $(id -un): it is not running, or this user may not use it.
Run make as the user that installed this folder (or one in the docker group).

The running installation was not changed.
EOF
            ;;
        refused)
            cat <<EOF

The registry ($2) refused to give this server the images.
They are private, and Docker on this server is not signed in to $2 as $(id -un) — never was,
or the token it was given has expired or been revoked. Each user has their own sign-in, so
running make with sudo and without it are not the same.

Sign in as the user that runs make, with a GitHub token that has only read:packages, then run
the same command again:

    docker login $2 -u <github-user>

The running installation was not changed.
EOF
            ;;
        missing)
            cat <<EOF

The registry has no such release under $3.
Check the version: it is the release's tag without the v (1.4.0, not v1.4.0).

The running installation was not changed.
EOF
            ;;
        *)
            cat <<EOF

Pulling from $2 failed: often no network, or the registry is down.
Try again in a moment.

The running installation was not changed.
EOF
            ;;
    esac
}
