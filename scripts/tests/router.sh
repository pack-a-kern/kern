#!/bin/sh
# The router that shares a server's ports 80 and 443 (ADR 0035, scripts/router.sh), tried for real.
#
#   1. Its configuration: what a routes file gives, a name or alias that is not one refused, a domain already
#      routed elsewhere refused, and a configuration HAProxy rejects leaving the old one in place.
#   2. Two installations behind one router, each an edge with this repository's own Caddy global options
#      (docker/caddy/Caddyfile — the PROXY protocol rules), on the pinned images: each name reaches its own,
#      an unknown name is refused, the edge sees the visitor's address and not the router's, and a PROXY header
#      sent around the router is refused.
#
# Everything on its own ports, network and folder, so a router already on this machine is not touched.
# Needs Docker and curl. Usage: make test-router

set -eu

ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/../.." && pwd)"
WORK="$(mktemp -d)"
NETWORK="kern-router-test-$$"
EDGES=''

cleanup() {
    for edge in $EDGES; do docker rm -f "$edge" >/dev/null 2>&1 || true; done
    if [ -f "$WORK/router/compose.yaml" ]; then
        docker compose --project-directory "$WORK/router" -p "kern-router-test-$$" --env-file "$WORK/router/.env" down -v >/dev/null 2>&1 || true
    fi
    rm -rf "$WORK"
}
trap cleanup EXIT INT TERM

FAILED=0

check() {
    if [ "$2" = "$3" ]; then
        printf '  ok    %s\n' "$1"
    else
        printf '  FAIL  %s: expected [%s], got [%s]\n' "$1" "$3" "$2"
        FAILED=1
    fi
}

refused() {
    if "$@" >/dev/null 2>&1; then printf 'accepted'; else printf 'refused'; fi
}

ROUTER="$ROOT/scripts/router.sh"
export KERN_ROUTER_DIR="$WORK/router"
mkdir -p "$KERN_ROUTER_DIR"
# Its own ports, network and addresses; the rest from the example the release ships.
sed -e "s/^KERN_ROUTER_HTTP_PORT=.*/KERN_ROUTER_HTTP_PORT=18080/" \
    -e "s/^KERN_ROUTER_HTTPS_PORT=.*/KERN_ROUTER_HTTPS_PORT=18443/" \
    -e "s/^KERN_ROUTER_NETWORK=.*/KERN_ROUTER_NETWORK=$NETWORK/" \
    -e "s#^KERN_ROUTER_SUBNET=.*#KERN_ROUTER_SUBNET=172.31.250.0/24#" \
    -e "s#^KERN_ROUTER_EDGE_RANGE=.*#KERN_ROUTER_EDGE_RANGE=172.31.250.128/25#" \
    -e "s/^KERN_ROUTER_ADDRESS=.*/KERN_ROUTER_ADDRESS=172.31.250.2/" \
    -e "s/^KERN_ROUTER_PER_SOURCE_CONNECTIONS=.*/KERN_ROUTER_PER_SOURCE_CONNECTIONS=20/" \
    "$ROOT/docker/router/router.env.example" > "$KERN_ROUTER_DIR/.env"
# A project name of its own, so `compose` in router.sh never reaches a real router on this machine.
printf 'COMPOSE_PROJECT_NAME=kern-router-test-%s\n' "$$" >> "$KERN_ROUTER_DIR/.env"

printf '\nThe configuration\n'

check 'a name that is not a domain is refused' "$(refused "$ROUTER" add 'a.test;bind' kern-edge-a)" refused
check 'an IP address is refused' "$(refused "$ROUTER" add 192.0.2.10 kern-edge-a)" refused
check 'an alias that is not a plain name is refused' "$(refused "$ROUTER" add a.example.test 'edge a')" refused
check 'a name with a line break in it is refused' "$(refused "$ROUTER" add "$(printf 'a.example.test\n}{ bind :9999')" kern-edge-a)" refused
check 'removing with no domain is refused' "$(refused "$ROUTER" remove)" refused
check 'the installer asks the same rule: a domain' "$(refused "$ROUTER" valid-domain Tax.Example.Test)" accepted
check '… a single label is not one' "$(refused "$ROUTER" valid-domain localhost)" refused

"$ROUTER" add a.example.test kern-edge-a >/dev/null
"$ROUTER" add B.Example.Test kern-edge-b >/dev/null
check 'two routes, the domain lower-cased' "$("$ROUTER" list | tr '\n' ' ')" 'a.example.test kern-edge-a b.example.test kern-edge-b '
check 'a domain routed elsewhere is refused' "$(refused "$ROUTER" add a.example.test kern-edge-b)" refused
check 'the same route again changes nothing' "$(refused "$ROUTER" add a.example.test kern-edge-a)" accepted
check "an alias another domain uses is refused" "$(refused "$ROUTER" add c.example.test kern-edge-b)" refused
check 'an unknown name has a refusing backend' \
    "$(grep -c 'default_backend refused_https' "$KERN_ROUTER_DIR/conf/haproxy.cfg")" 1

cp "$KERN_ROUTER_DIR/conf/haproxy.cfg" "$WORK/before.cfg"
sed -i 's/^KERN_ROUTER_MAXCONN=.*/KERN_ROUTER_MAXCONN=20000 x/' "$KERN_ROUTER_DIR/.env"
# A mark in the router's compose file: a refused change must not replace it either.
printf '# untouched\n' >> "$KERN_ROUTER_DIR/compose.yaml"
check 'a setting that is not one value is refused' "$(refused "$ROUTER" add c.example.test kern-edge-c)" refused
check '… and the old configuration stays' "$(cmp -s "$WORK/before.cfg" "$KERN_ROUTER_DIR/conf/haproxy.cfg" && echo same)" same
check '… and so do the routes' "$("$ROUTER" list | wc -l | tr -d ' ')" 2
check '… and the compose file' "$(tail -n 1 "$KERN_ROUTER_DIR/compose.yaml")" '# untouched'
sed -i 's/^KERN_ROUTER_MAXCONN=.*/KERN_ROUTER_MAXCONN=20000/' "$KERN_ROUTER_DIR/.env"
printf 'KERN_ROUTER_BIND=0.0.0.0:9999:1\n' >> "$KERN_ROUTER_DIR/.env"
check 'a listen address that is not one is refused' "$(refused "$ROUTER" add c.example.test kern-edge-c)" refused
sed -i '$d' "$KERN_ROUTER_DIR/.env"
cp "$ROOT/docker/router/compose.yaml" "$KERN_ROUTER_DIR/compose.yaml"
check 'a router folder that is not a plain path is refused' "$(KERN_ROUTER_DIR="$(printf '/tmp/x\nEVIL=1')" refused "$ROUTER" list)" refused
check 'an accented name is not a domain, whatever the locale' "$(LC_ALL=C.UTF-8 refused "$ROUTER" valid-domain 'caf\303\251.example.test')" refused

mkdir "$KERN_ROUTER_DIR/.lock"
check 'a change while another holds the lock is refused' "$(refused "$ROUTER" add c.example.test kern-edge-c)" refused
check '… and the lock stays the other'"'"'s' "$([ -d "$KERN_ROUTER_DIR/.lock" ] && echo held)" held
rmdir "$KERN_ROUTER_DIR/.lock"

# Docker stood in for by scripts: an old Compose, and a HAProxy check that takes a while.
mkdir -p "$WORK/stub"
cat > "$WORK/stub/docker" <<'STUB'
#!/bin/sh
[ "$1 $2" = 'compose version' ] && echo 2.20.3 && exit 0
sleep 3
exit 1
STUB
chmod +x "$WORK/stub/docker"
check 'a Compose older than 2.24 is refused' "$(PATH="$WORK/stub:$PATH" refused "$ROUTER" check-compose)" refused
PATH="$WORK/stub:$PATH" "$ROUTER" add c.example.test kern-edge-c >/dev/null 2>&1 &
changer=$!
sleep 1
kill -TERM "$changer"
wait "$changer" 2>/dev/null || true
check 'a change stopped half-way leaves no lock' "$([ -d "$KERN_ROUTER_DIR/.lock" ] && echo held || echo free)" free
check '… and the routes as they were' "$("$ROUTER" list | wc -l | tr -d ' ')" 2

printf 'a.example.test kern-edge-a\nnot a route at all\n' > "$WORK/hand-edited"
check 'a hand-edited routes line is not turned into configuration' "$(refused "$ROUTER" render "$WORK/hand-edited")" refused
printf 'a.example.test kern-edge-a\nb.example.test 203.0.113.9:443#' > "$WORK/no-newline"
check '… nor one on a last line with no newline' "$(refused "$ROUTER" render "$WORK/no-newline")" refused
printf 'a.example.test kern-edge-a\nb.example.test kern-edge-a\n' > "$WORK/shared-alias"
check '… nor two domains on one alias' "$(refused "$ROUTER" render "$WORK/shared-alias")" refused

# The awk Debian and Ubuntu ship by default (mawk) ignores `{m,n}` in a pattern; a check written with one refused
# every route there. The same files, rendered with it: CI installs it, so this runs there.
if command -v mawk >/dev/null 2>&1; then
    mkdir -p "$WORK/mawk"
    ln -s "$(command -v mawk)" "$WORK/mawk/awk"
    printf 'a.example.test kern-edge-a\nb.example.test kern-edge-b\n' > "$WORK/good"
    check 'with mawk, good routes render' "$(PATH="$WORK/mawk:$PATH" refused "$ROUTER" render "$WORK/good")" accepted
    check '… and a bad one is still refused' "$(PATH="$WORK/mawk:$PATH" refused "$ROUTER" render "$WORK/no-newline")" refused
else
    printf '  skip  mawk is not installed here (CI runs these)\n'
fi

# A router set up by a newer release is not put back by an older one.
printf '99\n' > "$KERN_ROUTER_DIR/revision"
check 'a newer router is not downgraded (configuration)' "$(refused "$ROUTER" add c.example.test kern-edge-c)" refused
printf '2\n' > "$KERN_ROUTER_DIR/revision"
sed -i 's/haproxy:[0-9.]*-alpine/haproxy:99.0.0-alpine/' "$KERN_ROUTER_DIR/compose.yaml"
check '… nor its image' "$(refused "$ROUTER" add c.example.test kern-edge-c)" refused
cp "$ROOT/docker/router/compose.yaml" "$KERN_ROUTER_DIR/compose.yaml"
printf '99\n' > "$KERN_ROUTER_DIR/revision"
check '… nor by removing a route' "$(refused "$ROUTER" remove a.example.test)" refused
check '… which stays' "$("$ROUTER" list | grep -c '^a.example.test ')" 1
printf '2\n' > "$KERN_ROUTER_DIR/revision"

printf '\nTwo installations behind one router\n'

"$ROUTER" up >/dev/null 2>&1 || { printf '  FAIL  the router did not start\n'; exit 1; }

# The edge's own global options — the PROXY protocol rules under test — and a site that answers with its
# name and the address it believes the visitor has.
awk 'NR == 1, /^}$/' "$ROOT/docker/caddy/Caddyfile" | sed '1,/^{$/{/^{$/!d}' > "$WORK/Caddyfile"
cat >> "$WORK/Caddyfile" <<'EOF'
:8080 {
	respond "{$NAME} {remote_host}"
}
{$NAME}.example.test:8443 {
	tls internal
	respond "{$NAME} {remote_host}"
}
EOF
CADDY="$(sed -n 's/^FROM \(caddy:[^ ]*-alpine@sha256:[0-9a-f]*\)$/\1/p' "$ROOT/docker/caddy/Dockerfile" | head -n 1)"
[ -n "$CADDY" ] || { printf '  FAIL  no pinned Caddy image in docker/caddy/Dockerfile\n'; exit 1; }

# a and b behind the router; d an installation that publishes its own ports, so believes a PROXY header from nobody.
for name in a b d; do
    if [ "$name" = d ]; then from=''; else from=172.31.250.2/32; fi
    docker run -d --name "kern-edge-$name-$$" --network "$NETWORK" --network-alias "kern-edge-$name" \
        -e NAME="$name" -e KERN_EDGE_PROXY_FROM="$from" \
        -v "$WORK/Caddyfile:/etc/caddy/Caddyfile:ro" "$CADDY" >/dev/null
    EDGES="$EDGES kern-edge-$name-$$"
done

answer() {
    curl -sk --max-time 5 --resolve "$1:18443:127.0.0.1" "https://$1:18443/" || true
}

# The edges take a moment to issue their internal certificates, each on its own: both are waited for, not the
# first, or a slow runner finds the second still starting (the router answers 503 for it until then).
i=0
until { [ "$(answer a.example.test | cut -d' ' -f1)" = a ] && [ "$(answer b.example.test | cut -d' ' -f1)" = b ]; } \
    || [ "$i" -ge 60 ]; do
    i=$((i + 1))
    sleep 1
done

check 'a.example.test reaches installation a' "$(answer a.example.test | cut -d' ' -f1)" a
check 'b.example.test reaches installation b' "$(answer b.example.test | cut -d' ' -f1)" b
check 'port 80 routes by Host' "$(curl -s --max-time 5 -H 'Host: b.example.test' http://127.0.0.1:18080/ | cut -d' ' -f1)" b
check 'an unknown name is refused on 443' "$(refused curl -sk --max-time 5 --resolve nobody.example.test:18443:127.0.0.1 https://nobody.example.test:18443/)" refused
check 'an unknown name is refused on 80' "$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 -H 'Host: nobody.example.test' http://127.0.0.1:18080/)" 421
seen="$(answer a.example.test | cut -d' ' -f2)"
check "the edge sees the visitor's address, not the router's" "$([ -n "$seen" ] && [ "$seen" != 172.31.250.2 ] && echo visitor)" visitor

# Around the router: straight to an edge, from an address that is not the router's.
EDGE_A="$(docker inspect -f "{{(index .NetworkSettings.Networks \"$NETWORK\").IPAddress}}" "kern-edge-a-$$")"
check 'a PROXY header sent around the router is refused' \
    "$(refused curl -sf --max-time 5 --haproxy-protocol "http://$EDGE_A:8080/")" refused
check '… where a connection without one is served' "$(curl -s --max-time 5 "http://$EDGE_A:8080/" | cut -d' ' -f1)" a

# An installation with its own ports (KERN_EDGE_PROXY_FROM empty): a PROXY header is refused from anyone.
EDGE_D="$(docker inspect -f "{{(index .NetworkSettings.Networks \"$NETWORK\").IPAddress}}" "kern-edge-d-$$")"
check 'without the router, a PROXY header is refused from anyone' \
    "$(refused curl -sf --max-time 5 --haproxy-protocol "http://$EDGE_D:8080/")" refused
check '… and a plain connection is served' "$(curl -s --max-time 5 "http://$EDGE_D:8080/" | cut -d' ' -f1)" d

"$ROUTER" remove b.example.test >/dev/null
# The reload takes effect within a second or two: new workers start on the new configuration.
i=0
while [ "$(refused curl -sk --max-time 2 --resolve b.example.test:18443:127.0.0.1 https://b.example.test:18443/)" = accepted ] && [ "$i" -lt 10 ]; do
    i=$((i + 1))
    sleep 1
done
check 'a removed route is refused after the reload' "$(refused curl -sk --max-time 5 --resolve b.example.test:18443:127.0.0.1 https://b.example.test:18443/)" refused
check '… and the other still answers' "$(answer a.example.test | cut -d' ' -f1)" a

# One visitor cannot hold the router: past its connections at once (20 here), new ones are refused, for every
# installation, and served again when it lets go.
python3 -I -c '
import socket, time
held = []
for _ in range(25):
    try:
        held.append(socket.create_connection(("127.0.0.1", 18443), timeout=2))
    except OSError:
        pass
time.sleep(30)
' &
HOLDER=$!
sleep 2
# a.example.test, which is routed and answering: refused here only because of the limit.
check 'one visitor holding its connections is refused more' "$(answer a.example.test | cut -d' ' -f1)" ''
kill "$HOLDER" 2>/dev/null || true
wait "$HOLDER" 2>/dev/null || true
sleep 1
check '… and served once it lets go' "$(answer a.example.test | cut -d' ' -f1)" a

if [ "$FAILED" -ne 0 ]; then
    printf '\nThe router is wrong.\n' >&2
    exit 1
fi
printf '\nAll good.\n'
