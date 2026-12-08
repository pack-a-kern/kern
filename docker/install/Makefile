# Kern — the commands a server runs. Usage: make <target>
#
# This file is two things at once. On a server installed from a release it is the whole Makefile:
# docker/install/Dockerfile ships it as the release's `Makefile`, so a server has these targets and no
# others — every one of them works without the source code. In the repository it is included by the
# root Makefile, which adds the development targets (env, build, test, lint, check…) around it.
#
# Every target here was run for real while this file was written (see
# docs/handoff/001-docker-topology.md "How to verify"). Nothing aspirational.

SERVICE ?= app

.PHONY: compose-file install tls-ca up update down logs shell reload smoke migrate logos logos-off workspace-on workspace-off workspace-purge router-join router-leave router-status router-update

## Refuse to run compose without a service list.
##
## compose.yaml holds the application alone, so an unset COMPOSE_FILE resolves to the edge and the
## four PHP processes with no database behind them — a stack that starts and cannot boot. The
## variable lives in apps/api/.env, which compose reads itself, so a bare `docker compose` is
## correct too; this only catches a .env written before the split.
compose-file:
	@grep -q '^COMPOSE_FILE=' apps/api/.env || { \
		echo "apps/api/.env has no COMPOSE_FILE line, so compose would start a stack with no database."; \
		echo "Copy the line from apps/api/.env.example — it lists every service."; \
		exit 1; \
	}

## Install this on a server: ask the questions, generate every secret, bring the stack up.
##
## One command from a release's files (or a clone) to a working installation — the environment file, the TLS
## certificate, the frontend assets, the images, the migrations, the role catalogue, the first
## administrator, and a health check that fails the install if something it needs did not answer.
## It refuses to overwrite an existing apps/api/.env; `make install ARGS=--repair` re-runs everything
## after that file against an installation that is already there.
##
## On a development machine, `make env` is the other way in (the repository's own Makefile): it writes
## the same file from .env.example with every value still to fill in, and the dev shape of COMPOSE_FILE.
install:
	@scripts/install.sh $(ARGS)

## Write this installation's CA certificate to kern-ca.crt. Usage: make tls-ca
##
## Every certificate in the stack is issued by the `certs` service from one private CA, the edge's
## included when the site is reached by IP. Import this file once into a browser or a device as a
## trusted authority and the site stops warning — renewals included, since they come from the same CA.
## The certificate only: the CA's key never leaves its volume.
tls-ca: compose-file
	@docker compose exec -T certs cat /certs/public/ca.crt > kern-ca.crt
	@echo "Wrote kern-ca.crt — import it as a trusted certificate authority where you open the site."

## Start the full stack in the background.
up: compose-file
	@test -f apps/api/.env || { echo "apps/api/.env is missing — run \`make install\` first (\`make env\` on a development machine)."; exit 1; }
	docker compose up -d

## Move this installation to a published release. Usage: make update VERSION=1.4.0
##
## For an installation made from a release's files (docs/DEPLOYMENT.md "From a release"). Fetches that
## release's files and checks CI's signature on them before one is copied in, then pulls the release's
## images and checks theirs, and changes nothing if either fails; then applies the migrations and
## recreates what changed. Going back is the same with the older version, but a migration is not
## undone by it. Every step is in scripts/update.sh.
update: compose-file
	@scripts/update.sh $(VERSION)

## Stop and remove containers (volumes are kept).
down: compose-file
	docker compose down

## Tail logs. Usage: make logs [SERVICE=queue]
logs:
	docker compose logs -f --tail=200 $(SERVICE)

## Open a shell in a running service. Usage: make shell [SERVICE=postgres]
shell:
	docker compose exec $(SERVICE) sh -lc 'exec bash || exec sh'

## Apply apps/api/.env or compose changes to the running stack.
##
## PHP edits no longer need this: `docker/php/php.dev.ini`, mounted only by compose.dev.yaml,
## turns `opcache.validate_timestamps` back on in development, so php-fpm picks up an edited file on
## the next request exactly like a normal Laravel install. Production keeps it off.
##
## Still required when a container's *environment* changes, because compose reads apps/api/.env
## only when it creates a container. If the variable is one an infrastructure container is created
## with (DB_PASSWORD, AWS_ACCESS_KEY_ID, REDIS_PASSWORD, OPENBAO_TOKEN), name that service here too,
## or the two come up disagreeing.
reload: compose-file
	docker compose up -d --force-recreate $(SERVICE)

## Is the site actually up? Answers the question a green test suite does not.
##
## Asked by the site's own name (KERN_EDGE_SITE), sent to this machine: an edge with a domain answers only
## to that name, so asking by 127.0.0.1 got nothing from a site that was up. By IP address when the site is
## reached by one. The port is the one this installation publishes, or the router's when it is behind one.
smoke:
	@site="$$(sed -n 's/^KERN_EDGE_SITE=//p' apps/api/.env | tail -n 1)"; \
	case ":$$(sed -n 's/^COMPOSE_FILE=//p' apps/api/.env | tail -n 1):" in \
		*:compose.services/edge-router.yaml:*) port="$$(scripts/router.sh setting KERN_ROUTER_HTTPS_PORT)" ;; \
		*) port="$$(sed -n 's/^EDGE_HTTPS_PORT=//p' apps/api/.env | tail -n 1)" ;; \
	esac; \
	port="$${port:-443}"; \
	if printf '%s' "$$site" | grep -Eqx '([A-Za-z0-9]([A-Za-z0-9-]*[A-Za-z0-9])?\.)+[A-Za-z]{2,}'; then \
		set -- --resolve "$$site:$$port:127.0.0.1"; base="https://$$site:$$port"; \
	else \
		set --; base="https://127.0.0.1:$$port"; \
	fi; \
	curl -sk "$$@" -o /dev/null -w 'login page: %{http_code}\n' "$$base/login"; \
	curl -sk "$$@" -o /dev/null -w 'settings api (expect 401 when signed out): %{http_code}\n' \
		-H 'Accept: application/json' "$$base/api/v1/settings"

## Apply the migrations, then set the application's database role up to match.
##
## Its own container, as the database's owner — the running application connects as a role that owns
## nothing and so cannot create a table (`kern:db:grant-app-role` says why). `docker compose exec app
## php artisan migrate` therefore fails with "permission denied", by design: this is the way in.
migrate: compose-file
	docker compose run --rm migrate

## Switch a workspace on: taxos or companies (ADR 0034). Usage: make workspace-on NAME=companies
##
## Adds it to KERN_WORKSPACES, and for TaxOS its containers to COMPOSE_FILE (unless .env points at ones
## elsewhere); runs the migrations as the database owner, so its tables are created; recreates the processes
## that read it and adds its permissions. For the register, nothing is imported yet: Admin → Tasks,
## reference data first. Refuses while a task is running. Every step is in scripts/workspace.sh.
# NAME reaches the script through the environment (make exports a command-line variable), never pasted into the
# shell line, where `$(...)` in it would run before the script checks the name.
workspace-on: compose-file
	@scripts/workspace.sh on "$$NAME"

## Switch a workspace off. Its tables, rows and files are kept; workspace-on brings it back. The last one
## cannot be switched off. Usage: make workspace-off NAME=companies
workspace-off: compose-file
	@scripts/workspace.sh off "$$NAME"

## Delete a switched-off workspace and everything it holds — tables, files, permissions, task history — after
## its name is typed. Irreversible; the audit trail keeps its lines. Usage: make workspace-purge NAME=companies
workspace-purge: compose-file
	@scripts/workspace.sh purge "$$NAME"

## Put this installation behind the router that shares the server's ports 80 and 443 with other installations
## (ADR 0035), creating the router if there is none. Needs a domain (KERN_EDGE_SITE); a few seconds offline
## while the edge hands its ports to the router. Every step is in scripts/router.sh.
router-join: compose-file
	@scripts/router.sh join

## Take this installation out of the router: it publishes its own ports 80 and 443 again. Refused while another
## installation still uses the router, which keeps those ports.
router-leave: compose-file
	@scripts/router.sh leave

## Whether the router is running, and every domain it routes on this server.
router-status:
	@scripts/router.sh status

## The router on this release's pinned image, its configuration written again. `make update` does it too.
router-update:
	@scripts/router.sh up

## Serve bank logos from a folder on the host, read-only, no copying. Usage: make logos DIR=/abs/path
##
## The application reads a bank's logo from a folder — by default one inside its own storage volume,
## which only `docker compose cp` can reach. This points it at a folder on the host instead: the path
## is recorded in apps/api/.env as BANKS_LOGOS_HOST_PATH, compose.logos.yaml is added to that file's
## COMPOSE_FILE, and `app` is recreated with the folder mounted read-only where it already looks. Add
## or replace files in the folder at any time afterwards and press "Read again" on the banks settings
## screen — no restart, no copy, no permission to change them from inside the container. Reverse it
## with `make logos-off`. Nothing is mapped until this is run, and no path is assumed.
logos: compose-file
	@test -n "$(DIR)" || { echo "Usage: make logos DIR=/absolute/path/to/logos"; exit 1; }
	@test -d "$(DIR)" || { echo "$(DIR) is not a directory."; exit 1; }
	@abs="$$(cd "$(DIR)" && pwd)"; \
		if grep -q '^BANKS_LOGOS_HOST_PATH=' apps/api/.env; then \
			sed -i "s|^BANKS_LOGOS_HOST_PATH=.*|BANKS_LOGOS_HOST_PATH=$$abs|" apps/api/.env; \
		else printf 'BANKS_LOGOS_HOST_PATH=%s\n' "$$abs" >> apps/api/.env; fi; \
		grep -q '^COMPOSE_FILE=.*compose\.logos\.yaml' apps/api/.env || sed -i 's|^\(COMPOSE_FILE=.*\)|\1:compose.logos.yaml|' apps/api/.env
	docker compose up -d app
	docker compose exec -T app php artisan kern:banks:logos
	@echo "Bank logos now served from $(DIR) (read-only). Add or replace files there and press Read again on the banks settings screen."

## Stop serving bank logos from the host folder — reverse of make logos.
logos-off: compose-file
	@sed -i 's|:compose\.logos\.yaml||g; /^BANKS_LOGOS_HOST_PATH=/d' apps/api/.env
	docker compose up -d app
	@echo "Host logo folder unmapped — the app uses its own storage volume again."
