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

[ "$FAILED" -eq 0 ] || exit 1
