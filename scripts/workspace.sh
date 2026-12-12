#!/bin/sh
# Switch a workspace on or off, or delete one (ADR 0034). Usage: scripts/workspace.sh on|off|purge taxos|companies
# — or `make workspace-on NAME=…`, `make workspace-off NAME=…`, `make workspace-purge NAME=…`, which are this.
#
#   on     The workspace added to KERN_WORKSPACES; for TaxOS, the containers it needs (virus scanner, document
#          processing, browser) added to COMPOSE_FILE unless .env points at ones elsewhere; the migrations, as the
#          database owner, so its tables are created; for Companies, the database's memory raised from the default
#          (POSTGRES_MEMORY_LIMIT); the processes recreated to read it; its permissions synced.
#   off    The workspace removed from KERN_WORKSPACES, and TaxOS's containers from COMPOSE_FILE. Every table, row
#          and file is kept: `on` brings it back as it was. The last workspace cannot be switched off.
#   purge  A switched-off workspace and everything it holds, deleted after its name is typed: its tables, its
#          files, its permissions, its tasks' history. Irreversible. Runs in a one-off container as the database
#          owner, the only process that loads the workspace (KERN_PURGE_WORKSPACE); nothing else runs it then.
#
# Each refuses while a task is running, rather than recreating the workers under it. Never from the web
# application: only someone with a shell on this server switches or deletes a workspace.

set -eu

ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)"
cd "$ROOT"

ENV_FILE=apps/api/.env
# set_env KEY VALUE
# shellcheck source=scripts/env-file.sh
. scripts/env-file.sh

die() {
    printf '\n%s\n' "$*" >&2
    exit 1
}

step() {
    printf '\n── %s\n' "$1"
}

[ -f "$ENV_FILE" ] || die "$ENV_FILE is missing — this folder was never installed (make install)."

ACTION="${1:-}"
NAME="${2:-}"

case "$NAME" in
    taxos | companies) ;;
    *) die 'Usage: scripts/workspace.sh on|off|purge taxos|companies (make workspace-on NAME=taxos, …).' ;;
esac

# The installed workspaces, comma-separated, without NAME — and with it, at the end.
without_name() {
    printf '%s' "$(env_value KERN_WORKSPACES)" | tr ',' '\n' | grep -vx "$NAME" | paste -sd, - || true
}

is_installed() {
    printf '%s' "$(env_value KERN_WORKSPACES)" | tr ',' '\n' | grep -qx "$NAME"
}

no_task_running() {
    docker compose exec -T app php artisan kern:operations:running \
        || die 'Nothing was changed. Run this again when the task has finished (Admin → Tasks shows it).'
}

# The variables are read when a container is created, so every process that boots the application is recreated.
# `--remove-orphans` stops a container COMPOSE_FILE no longer names: TaxOS's, once it is off.
recreate_workers() {
    docker compose up -d --remove-orphans
    docker compose up -d --force-recreate app queue scheduler reverb
}

# TaxOS's own containers, each with the variable that says it runs elsewhere instead. The installer plans the same
# three by its answers (install.sh, plan_services); a fourth is added in both.
TAXOS_SERVICES='clamav:CLAMAV_HOST python:PROCESSING_URL browser:BROWSER_WORKER_URL'

# Off, each leaves the list — with python's development overlay, python.dev.yaml.
compose_without_taxos() {
    names="$(printf '%s' "$TAXOS_SERVICES" | tr ' ' '\n' | cut -d: -f1 | paste -sd'|' -)"
    printf '%s' "$(env_value COMPOSE_FILE)" | tr ':' '\n' \
        | grep -vxE "compose\\.services/($names|python\\.dev)\\.yaml" | paste -sd: -
}

compose_with_taxos() {
    list="$(env_value COMPOSE_FILE)"
    for entry in $TAXOS_SERVICES; do
        file="compose.services/${entry%%:*}.yaml"
        case ":$list:" in *":$file:"*) continue ;; esac
        [ -z "$(env_value "${entry#*:}")" ] || continue
        list="$list:$file"
    done
    printf '%s' "$list"
}

case "$ACTION" in
    on)
        is_installed && die "$NAME is already on."

        step 'Checking no task is running'
        no_task_running

        BEFORE_WORKSPACES="$(env_value KERN_WORKSPACES)"
        BEFORE_COMPOSE="$(env_value COMPOSE_FILE)"
        restore() {
            set_env KERN_WORKSPACES "$BEFORE_WORKSPACES"
            set_env COMPOSE_FILE "$BEFORE_COMPOSE"
        }

        step "Switching $NAME on and creating its tables"
        set_env KERN_WORKSPACES "$(printf '%s' "$BEFORE_WORKSPACES,$NAME" | sed 's/^,//')"
        [ "$NAME" != taxos ] || set_env COMPOSE_FILE "$(compose_with_taxos)"
        # As the database owner: the application's own role cannot create a table.
        docker compose run --rm -T migrate || {
            restore
            die "The migrations failed, so $NAME was switched back off. Their output is above."
        }

        # Before the containers are recreated, so the database comes back with the room the register needs.
        [ "$NAME" != companies ] || size_postgres_for_workspaces

        step 'Restarting the application'
        recreate_workers
        docker compose exec -T app php artisan kern:access:sync

        printf '\n%s is on.\n' "$NAME"
        [ "$NAME" != companies ] || printf 'Open Companies → Imports and run the reference data first: every other import waits for it.\n'
        ;;

    off)
        is_installed || die "$NAME is already off."
        REMAINING="$(without_name)"
        [ -n "$REMAINING" ] || die "$NAME is the only workspace: an installation runs at least one. Switch another on first."

        step 'Checking no task is running'
        no_task_running

        step "Switching $NAME off"
        set_env KERN_WORKSPACES "$REMAINING"
        [ "$NAME" != taxos ] || set_env COMPOSE_FILE "$(compose_without_taxos)"
        recreate_workers
        # Its permissions leave the roles; the permissions themselves stay until a purge.
        docker compose exec -T app php artisan kern:access:sync

        printf '\n%s is off. Its data is kept: make workspace-on NAME=%s brings it back as it was.\n' "$NAME" "$NAME"
        ;;

    purge)
        is_installed && die "$NAME is on. Switch it off first (make workspace-off NAME=$NAME): nothing may use it while it is deleted."

        # The workspace is loaded here, and only here: a container of its own, as the database owner.
        purge() {
            docker compose run --rm -T -e KERN_PURGE_WORKSPACE="$NAME" migrate php artisan kern:workspace:purge "$NAME" "$@"
        }

        step 'What would be deleted'
        purge --check || die 'Nothing was changed.'

        printf '\nThis deletes every table, row and file of %s, and its permissions and task history.\n' "$NAME"
        printf 'It cannot be undone. The audit trail keeps its lines.\n'
        printf '  Type "delete %s" to continue: ' "$NAME"
        IFS= read -r ANSWER || die 'Standard input ended. This asks a question, so it needs a terminal.'
        [ "$ANSWER" = "delete $NAME" ] || die 'Not confirmed. Nothing was changed.'

        step 'Checking no task is running'
        no_task_running

        step "Deleting $NAME"
        purge --confirmed
        ;;

    *)
        die 'Usage: scripts/workspace.sh on|off|purge taxos|companies (make workspace-on NAME=taxos, …).'
        ;;
esac
