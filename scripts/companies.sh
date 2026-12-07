#!/bin/sh
# Switch the companies module on or off, or remove it (ADR 0033 §3). Usage: scripts/companies.sh on|off|purge
# — or `make companies`, `make companies-off`, `make companies-purge`, which are this.
#
#   on     COMPANIES_ENABLED=true; the migrations (as the database owner, so the tables are created); the
#          workers recreated to read it; the module's permissions added to the catalogue. Nothing is imported:
#          that starts from Companies → Imports, with the reference data first.
#   off    COMPANIES_ENABLED=false; the workers recreated. Every table, row and file is kept, and `on` brings
#          the module back as it was.
#   purge  everything the module holds deleted, after the confirmation is typed: its tables through their own
#          migrations, its evidence files, its permissions, its tasks' history. Irreversible.
#
# Each refuses while a task is running, rather than recreating the workers under it.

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

no_task_running() {
    docker compose exec -T app php artisan kern:operations:running \
        || die 'Nothing was changed. Run this again when the task has finished (Admin → Tasks shows it).'
}

# The variable is read when a container is created, so every process that boots the application is recreated.
recreate_workers() {
    docker compose up -d --force-recreate app queue scheduler reverb
}

switch_off() {
    set_env COMPANIES_ENABLED false
    recreate_workers
}

case "${1:-}" in
    on)
        step 'Checking no task is running'
        no_task_running

        step 'Switching the module on and creating its tables'
        set_env COMPANIES_ENABLED true
        # As the database owner: the application's own role cannot create a table.
        docker compose run --rm -T migrate || {
            set_env COMPANIES_ENABLED false
            die 'The migrations failed, so the module was switched back off. Their output is above.'
        }

        step 'Restarting the application'
        recreate_workers
        docker compose exec -T app php artisan kern:access:sync

        printf '\nThe companies module is on. Open Companies → Imports and run the reference data first:\n'
        printf 'every other import waits for it.\n'
        ;;

    off)
        step 'Checking no task is running'
        no_task_running

        step 'Switching the module off'
        switch_off
        printf '\nThe companies module is off. Its data is kept: make companies brings it back as it was.\n'
        ;;

    purge)
        step 'What would be deleted'
        docker compose exec -T app php artisan companies:purge --check \
            || die 'Nothing was changed.'

        printf '\nThis deletes every table, row and evidence file of the companies module, and its\n'
        printf 'permissions and task history. It cannot be undone.\n'
        printf '  Type "delete companies" to continue: '
        IFS= read -r ANSWER || die 'Standard input ended. This asks a question, so it needs a terminal.'
        [ "$ANSWER" = 'delete companies' ] || die 'Not confirmed. Nothing was changed.'

        step 'Checking no task is running'
        no_task_running

        step 'Switching the module off, so nothing writes while it is removed'
        switch_off

        step 'Deleting the tables, the files and what the module left behind'
        # As the database owner, the one role allowed to drop a table.
        docker compose run --rm -T migrate php artisan companies:purge --confirmed
        ;;

    *)
        die 'Usage: scripts/companies.sh on|off|purge (make companies, make companies-off, make companies-purge).'
        ;;
esac
