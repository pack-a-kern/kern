# 061 — The router: several installations on one server

**Milestone:** (outside the milestones) **Status:** ADR 0035 built — ADR 0034's step 5.
**Date:** 2026-12-08

## What was built

- **`docker/router/`** — `compose.yaml` (HAProxy 3.4 LTS, pinned by digest; its own unprivileged user,
  read-only root, no capabilities, healthcheck on a local `/healthz`) and `router.env.example` (ports, network,
  subnet, edge range, fixed address, limits, timeouts). Copied to `KERN_ROUTER_DIR` (default `/srv/kern-router`)
  and run there as the Compose project `kern-router`.
- **`scripts/router.sh`** — `up`, `add DOMAIN ALIAS`, `remove DOMAIN`, `join [--router-only]`, `leave`, `list`,
  `status`, `render ROUTES`. Every change validates the domain and the alias, refuses a domain already routed
  elsewhere, renders the configuration from `routes`, checks it with the pinned HAProxy (`haproxy -c`, no network)
  and only then swaps it in and reloads (`USR2`, master-worker). One change at a time (a lock directory).
- **The edge.** `compose.services/edge-router.yaml` removes its host ports (`!reset`), joins the router's external
  network under `KERN_ROUTER_ALIAS`, and sets `KERN_EDGE_PROXY_FROM` to the router's address. The Caddyfile's
  `listener_wrappers` believe a PROXY v2 header from that address only and refuse one from anywhere else
  (`fallback_policy reject`) — on a direct installation from everywhere.
- **Installer** — asks "Will other installations share this server?" for a domain (yes by default), joins before
  the stack starts; `--repair` brings the router up when the installation is behind it; refuses Compose older than
  2.24. **`make update`** brings the router to the release first.
- **Make** (server): `router-join`, `router-leave`, `router-status`, `router-update`. (Repository):
  `test-router`.
- **Release bundle** ships `docker/router/` and `scripts/router.sh`; `make pins` checks the HAProxy pin.
- **Docs** — ADR 0035 "As built", ADR 0034 step 5, `DEPLOYMENT.md` §2 (table row and a section), README
  ("Several installations on one server"), `.env.example` (`KERN_ROUTER_*`).

## Security

- The router holds no certificate, key or secret and never decrypts: on 443 it reads the SNI name only.
- No Docker socket: routes are added by whoever runs `make` on the server.
- A name nobody registered is refused (closed on 443, `421` on 80); no default backend.
- Only the edges join the router's network; app, database, vault and the rest stay on their own networks.
- The visitor's address (throttling, sessions, audit) is believed from the router's fixed address only; edges get
  addresses from the upper half of the subnet, so the router's is never taken.
- Values reach the configuration only after validation — the routes file is validated again when rendered, by the
  same awk that renders it (an unterminated last line included), and settings are checked for their shape.
- One visitor cannot hold the shared router: connections at once and per ten seconds are capped per source
  (`KERN_ROUTER_PER_SOURCE_CONNECTIONS=256`, `KERN_ROUTER_PER_SOURCE_RATE=500`), half-closed connections end after
  10 s (`client-fin`/`server-fin`), `maxconn` 20000 with 512M and 65536 open files.
- An alias carries one domain: a second installation cannot answer to another's alias. `leave` counts others by
  domain, under the lock. An older release cannot downgrade the router (`KERN_ROUTER_DIR/revision`, image version).
- IPv4 only, edges resolved over IPv4 (`resolve-prefer ipv4`), matching the one address they believe.
- Pentest (Sonnet, 2026-12-08): one high (one client could exhaust the shared `maxconn` for an hour), two medium
  (alias reuse, downgrade), lows (unterminated routes line, settings unchecked, ADR wording) — all fixed above and
  tested. Edges can reach one another on the router network (as through the router); a PROXY header from one is
  refused. Docker access on the server is root and out of scope.

## Tests

`scripts/tests/router.sh` (`make test-router`, CI job "Router — two installations behind one"): 29 checks — bad
domain, IP address and alias refused; a domain routed elsewhere refused; a configuration HAProxy rejects leaves the
old configuration and routes; a hand-edited routes line refused; then a real router in front of two edges running
the Caddyfile's own global options: each name to its own on 443 and 80, unknown names refused on both, the edge sees
the visitor's address rather than the router's, a PROXY header sent around the router refused while a plain
connection is served, a removed route refused after the reload; alias reuse, line breaks, unterminated or doubled
routes lines, bad settings and downgrades refused; one visitor holding 20+ connections refused more, then served. `scripts/tests/install-optional-services.sh`
covers the new question (domain → yes by default, no when answered, never asked for an IP address).

## Open

- IPv6 on the router's network is not configured; it listens on the host's ports as Docker publishes them.
- `leave` is refused while others use the router; moving the last-but-one installation off a shared server is
  `scripts/router.sh remove DOMAIN` plus stopping it.
