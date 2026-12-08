#!/bin/sh
# The router that lets several installations share this server's ports 80 and 443 (ADR 0035).
#
#   scripts/router.sh up                     create the router, or bring it to this release's image and configuration
#   scripts/router.sh add DOMAIN ALIAS       route DOMAIN to the edge joined to the router's network as ALIAS
#   scripts/router.sh remove DOMAIN          stop routing DOMAIN; the others are untouched
#   scripts/router.sh join [--router-only]   put this installation behind the router (make router-join)
#   scripts/router.sh leave                  give it back its own ports 80 and 443 (make router-leave)
#   scripts/router.sh list                   the routes, one `domain alias` per line
#   scripts/router.sh status                 is it running, and what does it route (make router-status)
#   scripts/router.sh render ROUTES          print the configuration a routes file gives (no Docker; for the tests)
#   scripts/router.sh setting NAME           a router setting, from its .env or the release's default
#   scripts/router.sh dir                    the router's folder
#   scripts/router.sh valid-domain NAME      whether NAME is a domain the router can route (the installer asks)
#   scripts/router.sh check-compose          whether this Compose can run an edge behind the router (2.24+)
#
# The router lives in its own folder, KERN_ROUTER_DIR (default /srv/kern-router), as its own Compose project, so no
# installation's folder holds it and removing one never takes the others offline. Installations are found here,
# by whoever runs this with a shell on the server — never by giving the router the Docker socket, which is root on
# the server and has no place in a process that faces the internet.
#
# Every change: refuses a name that is not a plain domain and an alias that is not a plain name, so nothing reaches
# the configuration that is not one; refuses a domain already routed elsewhere, and an alias another domain uses;
# refuses to put back an older router than the one this server runs; checks the new configuration with HAProxy
# itself and keeps the old one when it fails; then reloads in place, and open connections finish on the old.

set -eu
# Byte by byte: in a UTF-8 locale `[a-z]` takes letters like é, and a domain or alias must be plain ASCII.
LC_ALL=C
export LC_ALL

die() {
    printf '\n%s\n' "$*" >&2
    exit 1
}

ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)"
TEMPLATE_DIR="$ROOT/docker/router"
ENV_FILE="$ROOT/apps/api/.env"
# shellcheck source=scripts/env-file.sh
. "$ROOT/scripts/env-file.sh"

# Where the router lives: the environment's, else the one this installation recorded when it joined, else the default.
ROUTER_DIR="${KERN_ROUTER_DIR:-$(env_value KERN_ROUTER_DIR)}"
ROUTER_DIR="${ROUTER_DIR:-/srv/kern-router}"
# A plain absolute path: it is written into each installation's .env and handed to Compose.
case "$ROUTER_DIR" in *'
'*) die 'KERN_ROUTER_DIR must be one line.' ;; esac
printf '%s' "$ROUTER_DIR" | grep -Eqx '/[A-Za-z0-9/._-]*' \
    || die "KERN_ROUTER_DIR must be a plain absolute path (letters, digits, / . _ -): $ROUTER_DIR"
# The configuration this script renders. Raised whenever render() changes, so an installation on an older release
# cannot put an older configuration back on a router a newer one set up (it is shared by every installation here).
REVISION=2
# `ports: !reset []` (compose.services/edge-router.yaml) needs it: an older Compose reads it as a list, and the edge
# would keep publishing 80 and 443 beside the router.
COMPOSE_MINIMUM=2.24.0
NL='
'

# A domain: lower-case labels of letters, digits and inner hyphens, at least two of them. No IP address: the router
# routes by the name a browser asks for, and an address carries none. grep -E, not awk: the awk Debian and Ubuntu
# ship by default (mawk 1.3.4) ignores `{m,n}`.
valid_domain() {
    # One line only: grep -x matches line by line, so a value with a newline in it would pass on any one of them.
    case "$1" in *"$NL"*) return 1 ;; esac
    printf '%s' "$1" | grep -Eqx '([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]([a-z0-9-]{0,61}[a-z0-9])?' \
        && [ "${#1}" -le 253 ]
}

# An alias: a Docker network alias, and part of a backend's name in the configuration.
valid_alias() {
    case "$1" in *"$NL"*) return 1 ;; esac
    printf '%s' "$1" | grep -Eqx '[a-z0-9][a-z0-9-]{0,62}'
}

# A setting from the router's .env, or its default from the example this release ships.
setting() {
    value="$(env_value "$1" "$ROUTER_DIR/.env")"
    [ -n "$value" ] || value="$(env_value "$1" "$TEMPLATE_DIR/router.env.example")"
    printf '%s' "$value"
}

# A setting that reaches the configuration, refused unless it has the shape it must: the router's .env is the
# router owner's, but a value pasted into haproxy.cfg is checked like any other.
checked() {
    value="$(setting "$1")"
    case "$value" in *"$NL"*) die "$1 in $ROUTER_DIR/.env is not one value." ;; esac
    printf '%s' "$value" | grep -Eqx "$2" || die "$1 in $ROUTER_DIR/.env is not valid: $value"
    printf '%s' "$value"
}

NUMBER='[1-9][0-9]{0,6}'
DURATION='[1-9][0-9]{0,5}(ms|s|m|h)'
IPV4='((25[0-5]|2[0-4][0-9]|1?[0-9]?[0-9])\.){3}(25[0-5]|2[0-4][0-9]|1?[0-9]?[0-9])'
PORT='[1-9][0-9]{0,4}'

# The line of a routes file that is not `domain alias`, or repeats a domain or an alias; nothing when all are good.
# awk reads the records (a last line with no newline included, exactly as the renderer below does) and finds the
# repeats; each value is then checked by valid_domain and valid_alias, the same checks `add` makes.
bad_route() {
    awk '
        NF == 0 { next }
        NF != 2 { print NR, "-", "-", "malformed"; next }
        { print NR, $1, $2, ((domain[$1]++ || alias[$2]++) ? "repeated" : "ok") }
    ' "$1" | while read -r line domain alias state; do
        if [ "$state" != ok ] || ! valid_domain "$domain" || ! valid_alias "$alias"; then
            printf '%s' "$line"
            break
        fi
    done
}

# The HAProxy configuration for a routes file: `domain alias` per line, one domain per alias and one alias per
# domain (two edges answering to one alias would share its traffic). Every value was validated on its way into
# that file and is checked again here, so a hand-edited line cannot become configuration either.
#
# Fixed here rather than settings: the timeouts that end a half-closed or never-finished connection (client-fin,
# server-fin, http-request, inspect-delay) and the per-source table's size and expiry are protections, not tuning —
# raising them only gives a slow client longer. The limits worth tuning are KERN_ROUTER_* in the router's .env.
render() {
    bad="$(bad_route "$1")"
    [ -z "$bad" ] || die "Line $bad of the routes file is not \`domain alias\`, or repeats a domain or an alias. Nothing was changed."

    maxconn="$(checked KERN_ROUTER_MAXCONN "$NUMBER")"
    connect="$(checked KERN_ROUTER_TIMEOUT_CONNECT "$DURATION")"
    idle="$(checked KERN_ROUTER_TIMEOUT_IDLE "$DURATION")"
    per_source="$(checked KERN_ROUTER_PER_SOURCE_CONNECTIONS "$NUMBER")"
    per_source_rate="$(checked KERN_ROUTER_PER_SOURCE_RATE "$NUMBER")"

    cat <<EOF
# Written by scripts/router.sh from $ROUTER_DIR/routes. Edited by hand, it is replaced on the next change.
global
    log stdout format raw local0
    maxconn $maxconn

defaults
    log global
    option dontlognull
    option dontlog-normal
    timeout connect $connect
    # Idle WebSockets live as long as the tunnel timeout. A side that has closed waits no longer than client-fin
    # or server-fin: without them a client that stops reading keeps its half of every connection for the idle hour.
    timeout client $idle
    timeout server $idle
    timeout tunnel $idle
    timeout client-fin 10s
    timeout server-fin 10s
    timeout http-request 10s

# Shared by every installation, so one visitor must not be able to hold all of it: connections at once, and new
# connections in ten seconds, counted per source address on both ports.
backend per_source
    stick-table type ipv6 size 200k expire 60s store conn_cur,conn_rate(10s)

# Docker's own resolver: an edge is found by its alias when a connection comes, so an installation that is down
# does not stop the router from starting, or the others from being reached.
resolvers docker
    nameserver docker 127.0.0.11:53
    hold valid 10s

frontend healthz
    mode http
    bind 127.0.0.1:8404
    monitor-uri /healthz

# Port 80: by Host, so each edge still answers its own ACME challenge and its own redirect to HTTPS.
frontend http
    mode http
    bind :8080
    tcp-request connection track-sc0 src table per_source
    tcp-request connection reject if { sc0_conn_cur gt $per_source } || { sc0_conn_rate gt $per_source_rate }
EOF
    awk 'NF == 2 { printf "    use_backend http_%s if { req.hdr(host),field(1,:),lower -m str %s }\n", $2, $1 }' "$1"
    cat <<EOF
    default_backend refused_http

# Port 443: by the name in the TLS hello, which is all that is read — the rest passes through encrypted.
frontend https
    mode tcp
    bind :8443
    tcp-request connection track-sc0 src table per_source
    tcp-request connection reject if { sc0_conn_cur gt $per_source } || { sc0_conn_rate gt $per_source_rate }
    tcp-request inspect-delay 5s
    tcp-request content reject unless { req.ssl_hello_type 1 }
EOF
    awk 'NF == 2 { printf "    use_backend https_%s if { req.ssl_sni,lower -m str %s }\n", $2, $1 }' "$1"
    cat <<'EOF'
    default_backend refused_https

# A name nobody routed: there is no default installation to fall into.
backend refused_http
    mode http
    http-request deny deny_status 421

backend refused_https
    mode tcp
    tcp-request content reject
EOF
    # One pair of backends per alias; the visitor's address goes ahead of each connection (PROXY v2), which the
    # edge believes from this router's IPv4 address only — so the edge is reached over IPv4 too.
    awk 'NF == 2 {
        printf "\nbackend http_%s\n    mode http\n    server edge %s:8080 send-proxy-v2 resolvers docker resolve-prefer ipv4 init-addr none\n", $2, $2
        printf "\nbackend https_%s\n    mode tcp\n    server edge %s:8443 send-proxy-v2 resolvers docker resolve-prefer ipv4 init-addr none\n", $2, $2
    }' "$1"
}

image() {
    sed -n 's/^ *image: *//p' "${1:-$TEMPLATE_DIR/compose.yaml}" | head -n 1
}

# The HAProxy version of an image reference (haproxy:3.4.9-alpine@sha256:… gives 3.4.9).
image_version() {
    printf '%s' "$1" | sed -n 's/^haproxy:\([0-9.]*\).*/\1/p'
}

# Whether $1 is a later version than $2.
later() {
    [ "$1" != "$2" ] && [ "$(printf '%s\n%s\n' "$1" "$2" | sort -V | tail -n 1)" = "$1" ]
}

check_compose() {
    version="$(docker compose version --short 2>/dev/null | sed 's/^v//')"
    # shellcheck disable=SC2016 # backticks name a command for the reader, not one to run
    [ -n "$version" ] || die 'docker compose is not available. This needs Compose v2 — `docker compose version` must answer.'
    ! later "$COMPOSE_MINIMUM" "$version" || die "docker compose $version is too old; this needs $COMPOSE_MINIMUM or later."
}

compose() {
    docker compose --project-directory "$ROUTER_DIR" -f "$ROUTER_DIR/compose.yaml" --env-file "$ROUTER_DIR/.env" "$@"
}

# The folder must exist, and be this user's to write, before anything else — the lock is made in it.
folder() {
    if ! mkdir -p "$ROUTER_DIR/conf" 2>/dev/null || [ ! -w "$ROUTER_DIR" ]; then
        die "$ROUTER_DIR cannot be written by $(id -un). Create it once: sudo mkdir -p $ROUTER_DIR && sudo chown $(id -un) $ROUTER_DIR"
    fi
}

# One change at a time, across installations: two installers adding at once would each write the routes file, and
# two releases updating at once would race the downgrade check. The lock goes with the script, however it ends: on
# a signal the script stops (it does not carry on with the lock gone), and the EXIT trap removes it.
lock() {
    mkdir "$ROUTER_DIR/.lock" 2>/dev/null || die "Another change to the router is under way (or one stopped half-way: remove $ROUTER_DIR/.lock once nothing is running)."
    trap 'rmdir "$ROUTER_DIR/.lock" 2>/dev/null || true' EXIT
    trap 'exit 130' INT
    trap 'exit 143' TERM
}

# Never back: the router is every installation's, and the newest release among them decides what it runs — its
# configuration (REVISION) and its image. Asked by apply(), so by every change, under the lock.
refuse_downgrade() {
    running_revision="$(cat "$ROUTER_DIR/revision" 2>/dev/null || echo 0)"
    case "$running_revision" in *[!0-9]* | '') running_revision=0 ;; esac
    running_version=''
    [ ! -f "$ROUTER_DIR/compose.yaml" ] || running_version="$(image_version "$(image "$ROUTER_DIR/compose.yaml")")"
    if [ "$running_revision" -gt "$REVISION" ] || { [ -n "$running_version" ] && later "$running_version" "$(image_version "$(image)")"; }; then
        die "The router here was set up by a newer release than this installation's. Update this installation first (make update), then run this again. Nothing was changed."
    fi
}

# The router's .env and routes on a first run (the .env is kept once written: it is the one answer every
# installation reads its network and address from). Under the lock.
prepare() {
    [ -f "$ROUTER_DIR/.env" ] || (umask 077 && cp "$TEMPLATE_DIR/router.env.example" "$ROUTER_DIR/.env")
    [ -f "$ROUTER_DIR/routes" ] || : > "$ROUTER_DIR/routes"
}

# Renders the routes given, checks the result with HAProxy, and only then makes them, the configuration, this
# release's compose file and its revision current — a refusal changes none of them. A running router reloads in
# place; one not running is left for `start` (on a first join it cannot bind 80 and 443 until this installation's
# edge has let go of them).
apply() {
    next_routes="$1"
    refuse_downgrade
    # Handed to Compose, not HAProxy, but checked the same way: where the router listens.
    checked KERN_ROUTER_BIND "$IPV4|::" >/dev/null
    checked KERN_ROUTER_HTTP_PORT "$PORT" >/dev/null
    checked KERN_ROUTER_HTTPS_PORT "$PORT" >/dev/null
    mkdir -p "$ROUTER_DIR/conf.next"

    # In a subshell, so a refusal (a bad line, a bad setting) leaves nothing half-written behind either.
    if ! (render "$next_routes") > "$ROUTER_DIR/conf.next/haproxy.cfg" \
        || ! docker run --rm --network none -v "$ROUTER_DIR/conf.next:/usr/local/etc/haproxy:ro" "$(image)" \
            haproxy -c -q -f /usr/local/etc/haproxy/haproxy.cfg; then
        rm -rf "$ROUTER_DIR/conf.next"
        rm -f "$next_routes"
        die 'The new configuration was refused, so nothing was changed: the router still routes what it did.'
    fi

    mv "$ROUTER_DIR/conf.next/haproxy.cfg" "$ROUTER_DIR/conf/haproxy.cfg"
    rmdir "$ROUTER_DIR/conf.next"
    mv "$next_routes" "$ROUTER_DIR/routes"
    cp "$TEMPLATE_DIR/compose.yaml" "$ROUTER_DIR/compose.yaml"
    printf '%s\n' "$REVISION" > "$ROUTER_DIR/revision"

    if running; then
        # A reload, not a stop: the master starts workers on the new configuration within a second, and the old
        # ones finish what is open.
        compose kill -s USR2 router >/dev/null 2>&1 \
            || die 'The configuration was written, but the router did not take the reload signal. Run make router-update.'
    fi
}

running() {
    [ -n "$(compose ps -q --status running router 2>/dev/null)" ]
}

# The network the edges join, created with the router (not started) when it does not exist yet.
network() {
    compose up --no-start router >/dev/null
}

route_add() {
    domain="$1"
    alias="$2"
    routed="$(awk -v d="$domain" '$1 == d { print $2; exit }' "$ROUTER_DIR/routes")"
    [ "$routed" != "$alias" ] || return 0
    [ -z "$routed" ] || die "$domain already goes to another installation ($routed). Take it out there first: make router-leave."
    # An alias is one edge: a second installation answering to it would share — and could take — the first's traffic.
    taken="$(awk -v a="$alias" '$2 == a { print $1; exit }' "$ROUTER_DIR/routes")"
    [ -z "$taken" ] || die "The alias $alias already carries $taken. Give this installation its own: KERN_ROUTER_ALIAS in apps/api/.env."
    { cat "$ROUTER_DIR/routes"; printf '%s %s\n' "$domain" "$alias"; } > "$ROUTER_DIR/routes.next"
    apply "$ROUTER_DIR/routes.next"
}

route_remove() {
    awk -v d="$1" '$1 != d' "$ROUTER_DIR/routes" > "$ROUTER_DIR/routes.next"
    apply "$ROUTER_DIR/routes.next"
}

lower() {
    printf '%s' "$1" | tr '[:upper:]' '[:lower:]'
}

# This installation (run from its folder): its domain, and the alias its edge has on the router's network.
installation() {
    [ -f "$ENV_FILE" ] || die "$ENV_FILE is missing — run this from an installation's folder."
    SITE="$(lower "$(env_value KERN_EDGE_SITE)")"
    valid_domain "$SITE" || die "KERN_EDGE_SITE ($SITE) is not a domain the router can route: it routes by name, so an installation reached by an IP address keeps its own ports 80 and 443."
    ALIAS="$(env_value KERN_ROUTER_ALIAS)"
    # Unique on this server, because the Compose project's name is: two projects cannot share containers. Two
    # names that come out the same here are refused by route_add, which says to set KERN_ROUTER_ALIAS.
    [ -n "$ALIAS" ] || ALIAS="kern-edge-$(env_value COMPOSE_PROJECT_NAME)"
    [ "$ALIAS" != kern-edge- ] || ALIAS="kern-edge-$(basename "$ROOT")"
    ALIAS="$(lower "$ALIAS" | tr -c 'a-z0-9\n' '-' | cut -c1-63 | sed 's/-*$//')"
    valid_alias "$ALIAS" || die "Cannot make an alias from this folder's name: $ALIAS. Set KERN_ROUTER_ALIAS in $ENV_FILE."
}

compose_files_with() {
    printf '%s' "$(env_value COMPOSE_FILE)" | tr ':' '\n' | grep -vx 'compose.services/edge-router.yaml' | paste -sd: -
}

ACTION="${1:-}"

case "$ACTION" in
    render)
        [ -f "${2:-}" ] || die 'Usage: scripts/router.sh render ROUTES_FILE'
        render "$2"
        ;;
    up)
        # This release's router: its compose file and pinned image, the routes rendered again, and started.
        check_compose
        folder
        lock
        prepare
        cp "$ROUTER_DIR/routes" "$ROUTER_DIR/routes.next"
        apply "$ROUTER_DIR/routes.next"
        compose up -d router
        ;;
    add)
        DOMAIN="$(lower "${2:-}")"
        valid_domain "$DOMAIN" || die "Not a domain name: ${2:-}."
        valid_alias "${3:-}" || die "Not an alias: ${3:-} (lower-case letters, digits and hyphens)."
        folder
        lock
        prepare
        route_add "$DOMAIN" "$3"
        printf 'The router sends %s to %s.\n' "$DOMAIN" "$3"
        ;;
    remove)
        DOMAIN="$(lower "${2:-}")"
        valid_domain "$DOMAIN" || die "Not a domain name: ${2:-}. Usage: scripts/router.sh remove DOMAIN"
        [ -f "$ROUTER_DIR/routes" ] || die "There is no router here ($ROUTER_DIR)."
        lock
        route_remove "$DOMAIN"
        printf 'The router no longer routes %s.\n' "$DOMAIN"
        ;;
    join)
        # `--router-only`: the installer's, before its stack exists — the edge is created with the rest of it.
        check_compose
        installation
        folder
        lock
        prepare
        route_add "$SITE" "$ALIAS"
        set_env KERN_ROUTER_DIR "$ROUTER_DIR"
        set_env KERN_ROUTER_ALIAS "$ALIAS"
        set_env KERN_ROUTER_NETWORK "$(setting KERN_ROUTER_NETWORK)"
        # Checked: it becomes the one address this edge believes a visitor's address from.
        set_env KERN_ROUTER_ADDRESS "$(checked KERN_ROUTER_ADDRESS "$IPV4")"
        set_env COMPOSE_FILE "$(compose_files_with):compose.services/edge-router.yaml"
        network
        if [ "${2:-}" != --router-only ]; then
            # The edge first: until it is recreated it holds 80 and 443, and the router cannot start. Seconds.
            (cd "$ROOT" && docker compose up -d --no-deps edge)
        fi
        running || compose up -d router
        printf '\n%s is now reached through the router, as %s.\n' "$SITE" "$ALIAS"
        ;;
    leave)
        installation
        [ -f "$ROUTER_DIR/routes" ] || die "There is no router here ($ROUTER_DIR)."
        lock
        # Counted by domain, under the lock: a route added meanwhile is counted too.
        others="$(awk -v d="$SITE" 'NF == 2 && $1 != d' "$ROUTER_DIR/routes" | wc -l | tr -d ' ')"
        [ "$others" -eq 0 ] \
            || die "$others other route(s) still use the router, which keeps ports 80 and 443, so this installation could not have them back. Nothing was changed. To remove this installation, stop it (make down) and take its route out: scripts/router.sh remove $SITE."
        route_remove "$SITE"
        set_env COMPOSE_FILE "$(compose_files_with)"
        compose stop router
        (cd "$ROOT" && docker compose up -d --no-deps edge)
        printf '\n%s publishes its own ports 80 and 443 again; the router is stopped.\n' "$SITE"
        ;;
    list)
        [ ! -f "$ROUTER_DIR/routes" ] || cat "$ROUTER_DIR/routes"
        ;;
    status)
        [ -f "$ROUTER_DIR/routes" ] || die "There is no router here ($ROUTER_DIR)."
        compose ps router
        printf '\nRoutes (%s):\n' "$ROUTER_DIR/routes"
        sed 's/^/  /' "$ROUTER_DIR/routes"
        ;;
    setting)
        setting "${2:?Usage: scripts/router.sh setting NAME}"
        ;;
    dir)
        printf '%s\n' "$ROUTER_DIR"
        ;;
    valid-domain)
        valid_domain "$(lower "${2:-}")"
        ;;
    check-compose)
        check_compose
        ;;
    *)
        die 'Usage: scripts/router.sh up | add DOMAIN ALIAS | remove DOMAIN | join [--router-only] | leave | list | status | render ROUTES | setting NAME | dir | valid-domain NAME | check-compose'
        ;;
esac
