#!/bin/sh
# scripts/registry.sh: a pull that works passes through untouched; one that fails says why in words —
# a registry that refuses this server, a release that does not exist, a Docker this user cannot reach.
# No Docker: stand-in commands print what Docker prints. `make test-registry`.

set -eu

ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/../.." && pwd)"
# shellcheck source=scripts/registry.sh
. "$ROOT/scripts/registry.sh"

FAILED=0
# expect NAME WANTED-STATUS TEXT-THE-OUTPUT-MUST-HOLD COMMAND...
expect() {
    name="$1" want="$2" holds="$3"
    shift 3
    if out="$(registry_pull ghcr.io/owner "$@" 2>&1)"; then got=0; else got=$?; fi
    if [ "$got" = "$want" ] && printf '%s' "$out" | grep -Fq -- "$holds"; then
        printf '  ok    %s\n' "$name"
    else
        printf '  FAIL  %s: status %s, output:\n%s\n' "$name" "$got" "$out"
        FAILED=1
    fi
}

docker_says() {
    printf '%s\n' "$1" >&2
    return 1
}

expect 'a pull that works passes its output through' 0 'pulled' printf 'pulled\n'
expect 'a refused pull says to sign in, to that registry' 1 'docker login ghcr.io -u' \
    docker_says 'Error response from daemon: error from registry: denied'
expect 'an unauthorized pull is a refusal too' 1 'refused to give this server the images' \
    docker_says 'Error response from daemon: Head "https://ghcr.io/v2/owner/kern-app/manifests/1.4.0": unauthorized'
expect 'a release that does not exist says so, with the registry path' 1 'no such release under ghcr.io/owner' \
    docker_says 'Error response from daemon: manifest unknown'
expect "this machine's Docker socket is not the registry's refusal" 1 'Docker itself is not reachable' \
    docker_says 'permission denied while trying to connect to the Docker daemon socket at unix:///var/run/docker.sock'
expect "anything else quotes Docker's own words" 1 'Docker: dial tcp: lookup ghcr.io: no such host' \
    docker_says 'dial tcp: lookup ghcr.io: no such host'

expect "a stray 'not found' is not taken for a missing release" 1 'Pulling from ghcr.io failed' \
    docker_says 'mirror lookup: not found'
# shellcheck disable=SC2016 # expanded by the inner sh, from the variable env passed it
expect 'a variable passed with env reaches the command' 0 'version 1.4.0' \
    env KERN_VERSION=1.4.0 sh -c 'printf "version %s\n" "$KERN_VERSION"'

# Docker's words are quoted with what a terminal would act on taken out. (The pull's own output is Docker's,
# shown as it always was; the line quoted under it is ours.)
escaped="$(registry_pull ghcr.io/owner docker_says "$(printf 'denied\033]0;owned\007')" 2>&1 | grep '^Docker: ')" || true
if [ -z "$escaped" ] || printf '%s' "$escaped" | grep -q "$(printf '\033')"; then
    printf '  FAIL  an escape sequence in Docker'"'"'s words reached the terminal\n'
    FAILED=1
else
    printf '  ok    Docker'"'"'s words are quoted without escape sequences\n'
fi

[ "$FAILED" -eq 0 ] || exit 1
