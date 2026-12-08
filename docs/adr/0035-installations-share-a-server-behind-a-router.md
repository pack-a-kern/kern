# ADR 0035 — Installations share a server behind a router

**Status:** accepted, built 2026-12-08 — ADR 0034's step 5 (see "As built" at the end)
**Date:** 2026-12-08
**Concerns:** `compose.yaml` (the edge's ports and networks); `docker/caddy/Caddyfile`; a new `docker/router/`;
`scripts/install.sh`, a new `scripts/router.sh`, `docker/install/Makefile`; `scripts/pins.sh`;
`docs/DEPENDENCY-POLICY.md`, `docs/DEPLOYMENT.md`; CI

## Context

ADR 0034 §7: two workspaces that must not share a database, storage, secrets, users or a domain are two
installations from the same release. Each installation is already its own folder, `.env` and Compose project, so
two of them share nothing — except ports 80 and 443, which only one edge can publish.

## Decision

### 1. HAProxy in front, passing TLS through

A router, **HAProxy**, owns ports 80 and 443 and forwards each connection by name to the installation it belongs
to. On 443 it reads only the name the browser asked for (SNI) and passes the encrypted bytes on untouched: it
holds no certificate, no key and no secret, and sees no request. Each installation keeps its own edge, its own
certificates and its own renewals. On 80 it forwards by `Host`, so each edge still answers its own ACME
challenge and its own redirect to HTTPS.

Why HAProxy: passing TLS through by name is what it is built for, with years behind it. Caddy, our edge, would
need the third-party `caddy-l4` module (pre-1.0) for it; nginx's `stream` handles 443 but needs a second mode
for 80. A name nobody registered is refused — there is no default installation to fall into.

The cost is under a millisecond per connection: nothing is decrypted or parsed past the name.

### 2. On by default, including the first installation

`install.sh` asks "Share this server with other installations?" — yes by default. Yes means the first install
creates the router and stands behind it, so a second one later changes nothing about the first: no new ports, no
downtime. No keeps today's direct `80:8080` / `443:8443`, for a server where something else owns 443.

### 3. Found by the installer, never by watching Docker

The router lives in its own folder, `KERN_ROUTER_DIR` (default `/srv/kern-router`), as its own Compose project
holding one file of routes — `domain installation` per line — and the HAProxy configuration generated from it.

The installer finds it there and adds its line; `make router-leave` (or `scripts/router.sh remove DOMAIN`, for an installation already gone) takes it out. HAProxy is never given the
Docker socket to discover installations itself: that socket is root on the server, and a router that faces the
internet must not hold it. The installer already runs as the administrator, so it does the adding.

Adding a route:
- refuses a name that is not a plain domain (letters, digits, `-`, `.`), so nothing reaches the configuration
  that is not a name;
- refuses a domain another installation already has;
- checks the generated configuration (`haproxy -c`) before replacing the old one, and keeps the old one if it
  fails;
- reloads HAProxy in place (`SIGUSR2`, master-worker mode): open connections finish on the old configuration.

### 4. A private network, not host ports

Behind the router an edge publishes no port on the host. It joins an external Docker network, `kern-router`,
under an alias named after its installation, and the router forwards to that alias. Nothing on the internet
reaches an edge except through the router, and only the edges join the network — the app, the database and the
rest stay on their installation's own network. The edges on it can reach one another, as any visitor can through
the router; a PROXY header from one is refused (§5), so an edge cannot pass itself off as the router.

### 5. The visitor's address survives: the PROXY protocol

Passed-through TLS arrives from the router's address, which would put every visitor behind one IP — login
throttling, lockouts, session lists and the audit log all read it. HAProxy therefore sends the visitor's address
ahead of each connection (PROXY protocol v2), and the edge reads it with Caddy's built-in `proxy_protocol`
listener wrapper, **allowed from the router's fixed address only**. A PROXY header from anywhere else is refused,
so the address cannot be forged from outside; Cloudflare (`KERN_EDGE_TRUSTED_PROXIES`) works behind the router
as it does without it.

### 6. Same rules as every other image

The HAProxy image is pinned by digest (`scripts/pins.sh`, `DEPENDENCY-POLICY`) and verified like the others. It
runs as its unprivileged user, read-only, with every capability dropped: it listens on 8080 and 8443 inside, and Docker publishes them as 80 and 443. It restarts on its own;
if it is down, every installation on the server is unreachable, and `make router-status` says so first.

## Build order

1. `docker/router/`: the Compose file, the HAProxy template (80 by `Host`, 443 by SNI, PROXY v2, unknown names
   refused), `scripts/router.sh` (`add`, `remove`, `list`, `status`: validate, generate, check, reload).
2. The edge: its ports leave `compose.yaml` for `compose.services/edge-direct.yaml` (today's `80:8080` /
   `443:8443`) or `compose.services/edge-router.yaml` (no host ports, the `kern-router` network and alias, and
   `proxy_protocol` allowed from the router only). `COMPOSE_FILE` lists one of them — the switch `make
   workspace-on|off` already uses — so a direct installation is unchanged. The router's address and network
   name come from `.env` (`KERN_ROUTER_ADDRESS`, `KERN_ROUTER_NETWORK`), with defaults.
3. `install.sh`: the question, creating the router when there is none, the route; `make router-status|leave|update`;
   `make router-join` to move an existing installation behind it (seconds of downtime, said beforehand).
4. Tests: the generator (bad names, duplicates, a configuration that fails its check), and in CI two
   installations behind one router — each answers on its name with its own certificate, an unknown name is
   refused, the app sees the client's real address, and a PROXY header sent around the router is refused.
5. README, `DEPLOYMENT`, a handoff note; ADR 0034's step 5 marked built.

## Open

- Two installations on **different** servers need none of this: each has its own 80 and 443, and DNS points each
  name at its server.

## As built (2026-12-08)

Built as decided, with one change to step 2 and the details below.

- **The edge's ports stay in `compose.yaml`.** The plan moved them into an `edge-direct.yaml` every installation
  would list. An installation updated from an older release has no such line in `COMPOSE_FILE`, and its edge would
  have come back with no ports at all. Instead `compose.services/edge-router.yaml` removes them (`ports: !reset
  []`), so a direct installation is unchanged and needs nothing. `!reset` needs Compose 2.24 or later; the
  installer checks.
- **Files.** `docker/router/compose.yaml` (HAProxy 3.4 LTS, pinned by digest, its own unprivileged user, read-only,
  no capabilities) and `docker/router/router.env.example`, copied to `KERN_ROUTER_DIR`; `scripts/router.sh`
  (`up`, `add`, `remove`, `join`, `leave`, `list`, `status`, `render`); `make router-join | router-leave |
  router-status | router-update` on a server, `make test-router` in the repository.
- **One answer for the network and the address.** The router's own `KERN_ROUTER_DIR/.env` holds them; `join`
  copies them into the installation's `.env`, so every installation on the server agrees. Edges get addresses
  from the upper half of the subnet only (`KERN_ROUTER_EDGE_RANGE`), so the router's fixed one is never taken.
- **The PROXY protocol, both ways.** The edge's `listener_wrappers` allow it from `KERN_EDGE_PROXY_FROM` (the
  router's address, set by the overlay) and refuse a connection that opens with a PROXY header from anywhere else
  (`fallback_policy reject`); on a direct installation the list is empty, so every such header is refused there.
- **Order on a first join.** The edge holds 80 and 443 until it is recreated, so `join` writes and checks the
  configuration, creates the network, recreates the edge, and only then starts the router: a few seconds offline.
  `leave` is refused while another installation still uses the router, which keeps the ports.
- **`make update`** brings the router to the release's image and configuration first, when the installation is
  behind it.
- **Hardened after a pentest.** One visitor cannot hold the router that every installation shares: connections
  at once and new connections per ten seconds are capped per source address (`KERN_ROUTER_PER_SOURCE_*`), and a
  side that has closed waits ten seconds, not the idle hour (`timeout client-fin`/`server-fin`). `maxconn` is
  20000 by default, with the memory and open files for it. An alias carries one domain only, so a second
  installation cannot answer to another's alias and share its traffic (or its ACME challenges). The routes file is
  validated by the same reader that renders it, a last line with no newline included; settings that reach the
  configuration are checked for their shape (`KERN_ROUTER_ADDRESS` must be an IPv4 address). An installation on an
  older release cannot put back an older configuration or HAProxy image (`KERN_ROUTER_DIR/revision`). The network
  is IPv4 only and edges are resolved over IPv4, matching the address they trust. `leave` counts the others by
  domain, under the lock.
- **What it does not defend against.** Anyone who can use Docker on the server is root there: they can start a
  container on the router's network under any alias, or at the router's address while it is stopped. The router
  assumes, like every installation, that only administrators have Docker.
- **Tested** (`scripts/tests/router.sh`, CI job "Router"): bad names and aliases refused; a domain routed
  elsewhere refused; a configuration HAProxy rejects leaves the old one and the routes as they were; then two
  installations behind one real router with the edge's own Caddy global options — each name to its own, unknown
  names refused on 80 and 443, the visitor's address seen rather than the router's, a PROXY header sent around the
  router refused, a removed route refused after the reload; an alias reused for another domain, a line break in a name, an
  unterminated or doubled routes line, a setting that is not one value, and a downgrade all refused; one visitor
  holding its connections refused more, and served again once it lets go.

**After the code-quality review (2026-12-08).** The routes file is validated by the same shell checks `add` uses,
not by awk patterns with `{m,n}` — mawk, Debian's and Ubuntu's default awk, ignores those and refused every route;
CI renders with mawk. The lock is taken before anything in the router's folder changes, and a signal ends the run
rather than continuing without it. `scripts/router.sh check-compose` is the one Compose 2.24 check, asked by the
installer and by `join`/`up`; `valid-domain` is the installer's question about a name. The router listens on IPv4
by default (`KERN_ROUTER_BIND`): through Docker's proxy every IPv6 visitor would arrive from one address.

**After the second pentest (2026-12-08).** Every change asks the downgrade check — `remove` and `leave` too — and
this release's compose file and revision are installed only once HAProxy has accepted the configuration. The
checks run in the C locale (`é` is not a letter there), and the router's folder, listen address and ports are
checked like its other settings. The environment file has one writer (`scripts/env-file.sh`): locked, one line per
key, a value with a line break refused, the old text kept until the new is in, and nothing left beside the file
when a run is stopped; `env_value` reads it as Compose does (the last line, quotes and ` #` comments).
`scripts/tests/env-file.sh` tests both, with mawk too.
