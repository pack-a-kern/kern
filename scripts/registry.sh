# shellcheck shell=sh
# Pulling a release from its registry, and saying in words what a failed pull means. Sourced by
# scripts/install.sh and scripts/update.sh, which both pull.
#
# Docker reports a refused pull as `error from registry: denied` and stops there. Usually the packages
# are private and this server is not signed in to the registry: never, as another user (each user has
# their own Docker sign-in, so `sudo make` and `make` differ), or with a token that has expired.
#
# registry_pull IMAGES COMMAND...
#   Runs COMMAND (a `docker pull` or `docker compose pull`), shows its output as it comes, and on
#   failure says why and what to do, then exits 1. IMAGES is the release's registry path
#   (ghcr.io/<owner>), as RELEASE and the environment file name it.
registry_pull() {
    registry_images="$1"
    shift
    registry_log="$(mktemp)"
    registry_status="$(mktemp)"

    # Output shown as it arrives and kept to read afterwards. The command's own status goes through
    # a file, because a pipeline's status is the last command's — `tee`'s, here — and inside an `if`,
    # so `set -e` does not end the group before the status is written.
    { if "$@" 2>&1; then registry_code=0; else registry_code=$?; fi; printf '%s' "$registry_code" >"$registry_status"; } \
        | tee "$registry_log"
    registry_code="$(cat "$registry_status")"
    registry_why="$(registry_reason "$registry_log")"
    # Docker's own last word, quoted: a caller may have sent the output itself to /dev/null.
    registry_said="$(grep -v '^[[:space:]]*$' "$registry_log" | tail -n 1)"
    rm -f "$registry_log" "$registry_status"
    [ "$registry_code" -eq 0 ] && return 0

    {
        printf '\nDocker: %s\n' "$registry_said"
        registry_explain "$registry_why" "${registry_images%%/*}" "$registry_images"
    } >&2
    exit 1
}

# registry_reason LOG — daemon, refused, missing or other, from Docker's own words for each. The
# daemon first: its "permission denied" is this machine's Docker socket, not the registry.
registry_reason() {
    if grep -Eiq 'docker daemon socket|docker\.sock|cannot connect to the docker daemon' "$1"; then
        printf 'daemon'
    elif grep -Eiq 'denied|unauthorized|authentication required|403 forbidden' "$1"; then
        printf 'refused'
    elif grep -Eiq 'manifest unknown|not found|no such manifest' "$1"; then
        printf 'missing'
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
