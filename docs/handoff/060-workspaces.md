# 060 — Workspaces: an installation runs TaxOS, Companies, or both

**Milestone:** (outside the milestones) **Status:** ADR 0034 steps 2–4 complete; step 5 (two installations on
one server) in [061](061-router.md).
**Date:** 2026-12-07

## What was built

### Step 2 — `KERN_WORKSPACES`

- **`App\Workspaces\InstalledWorkspaces`** reads `KERN_WORKSPACES` (`config/workspaces.php`) strictly at boot:
  `taxos`, `companies` or both, no default, no repeats. A missing or wrong value stops every process by name.
  It replaces `COMPANIES_ENABLED`; `scripts/update.sh` writes it for an older installation (`taxos`, plus
  `companies` where the old switch was true) and removes the old line.
- **Providers by workspace.** The workspace packages are `dont-discover` in `composer.json`;
  `bootstrap/providers.php` registers them through `LoadedWorkspaces` only for the installed workspaces. The
  core (platform, audit, notifications, operations) is discovered as before.
- **`AppServiceProvider::followTheWorkspaces()`** sets `companies.enabled` from the list (the package keeps its
  own variable for standalone use) and `tenancy.table` to null without TaxOS. The register's tasks, rate limit
  and listeners are registered only with it.
- **Routes, channels, props.** `routes/web.php` has three groups: the shared pages (account, audit, admin
  settings/users/jobs/tasks), TaxOS's and the register's. The API, `companies-api.php` and the taxpayer
  broadcast channels follow the same switch. `subjects`, `filingDeadline`, `currencies` and `documents` are
  shared only with TaxOS. `ShowUsersController` counts memberships only with TaxOS. `RequireBootstrapped`
  holds only someone whose active workspace is TaxOS.
- **Permissions by package.** `AccessCatalogue::declare()` (in `boot()`, after the config merge) lets a
  package add its group; `fiscal` and `spv` are declared by `kern/tax-romania`, `documents` by
  `kern/documents`, `companies` by `kern/companies` as before. `permissionsFor()` keeps only declared
  permissions, so a role that names an absent package's permission simply does not hold it.
- **Schema rule.** The audit trail's keys into `tax_subjects` moved from `kern/audit`'s migration into
  `kern/tax-romania` (`2026_12_07_100000_own_the_audit_keys_into_tax_subjects`, idempotent).
  `tests/Feature/Workspaces/NoKeyIntoAWorkspaceTest` fails on any key from the core or the other workspace
  into a workspace's tables (it caught the old audit key when restored).
- **Health.** The antivirus probe is "not configured" when `documents.clamav` is absent (no TaxOS).
- **CI** migrates each workspace alone from an empty database after the suite.

### Step 3 — the session workspace switch

- **`ActiveWorkspace`** is session state (`workspace`), re-checked on every request: not installed or no
  longer permitted, and the person is in the first installed workspace they may enter, or none (`/account`).
- **`workspace:{name}`** (`StayInActiveWorkspace`) on each workspace's page group: a workspace the person may
  not enter answers 404; one they may enter but are not in redirects to the active home, flashing which one
  (`workspaces.crossed`), which the shell shows as a toast with the switch.
- **`POST /workspace/{name}`** switches (CSRF, `whereIn` the installed names, 404 if not permitted).
  **`GET /workspace`** opens the active home. Sign-in, email verification, "log in as" and the `guest`
  redirect go there; `/` does too for a signed-in person, and to `/login` without TaxOS.
- **Shell.** The menu, the switcher and the taxpayer selector follow `workspaces.active`, not the address.
  The register's menu gained the shared section (account, audit, administration). No switcher with one
  workspace to enter.

### Step 4 — installer and server commands

- **`scripts/workspace.sh`** (`make workspace-on|off|purge NAME=…`) replaces `scripts/companies.sh` and the
  `companies*` targets. Each refuses while a task runs.
  - `on`: list, migrations as the owner (rolled back on failure), workers recreated, permissions synced; for
    TaxOS also its containers into `COMPOSE_FILE` unless `.env` points at ones elsewhere.
  - `off`: never the last one; TaxOS's containers leave `COMPOSE_FILE` and are removed.
  - `purge`: only a workspace already off; `--check` first, then `delete <name>` typed, then
    `kern:workspace:purge` in a one-off `migrate` container with `KERN_PURGE_WORKSPACE`.
- **`KERN_PURGE_WORKSPACE`** loads a switched-off workspace in that one process. `LoadedWorkspaces` refuses it
  in any process whose command is not `kern:workspace:purge` (web, queue, scheduler — even if left in `.env`)
  and for an installed workspace.
- **`kern:workspace:purge`** calls `companies:purge` for the register, and `TaxOsPurge` for TaxOS:
  1. Checks first and deletes nothing if any check fails: the folders are safe (no root, no `..`, none that is
     or holds the register's evidence folder on the same disk); every
     existing table is made by some migration; no key into TaxOS comes from outside the two audit tables.
  2. Files: `subjects/` on the object store and in quarantine, the source ledger's prefix, taxpayer pictures
     and issuer logos by the paths their rows name.
  3. Tables, in one transaction: the audit keys, then TaxOS's tables (one `DROP … RESTRICT` on Postgres,
     children first on SQLite), then its `migrations` rows.
  4. Traces: permissions and their grants, task history and switches (`RemoveWorkspaceTraces`, shared with
     the register's purge), `documents.`/`extraction.`/`sources.`/`legislation.` settings, TaxOS notices and
     their preferences. Audit rows are kept.
- **`NAME`** reaches `workspace.sh` through the environment, never pasted into the recipe's shell line.
- **Installer** asks what to run first. Without TaxOS it asks for no scanner, processing plane or browser,
  and installs none. `KERN_WORKSPACES` is written.

### Migrations merged

- **The core's and TaxOS's 163 migrations are 100**, one per table in its final state, in the order they must
  run: platform, audit, notifications, operations, legislation, investments, tax-romania, documents, then the
  tax-romania tables that point at documents. Companies' were merged before (058). Each file keeps the docblock
  of the migration that made its table and the comments that sat above its columns. No renames, no
  irreversible steps: `kern_unaccent` is created under its own name (platform), so switching TaxOS on after the
  core needs no workaround, and `SchemaRename` is gone.
- **A database the old migrations built keeps its tables.** Each package lists what it merged
  (`database/merged-migrations.php`). `MergedMigrations::ranBefore()`: all ran → the merged migration creates
  nothing; none ran → it creates the table; some ran → refused by name ("update to the last release before the
  merge first"). Each package's last merged migration forgets the old names. A few constraints still named
  after a table's old name (`counterparty_rule_tags_*`, `job_runs_*`, one fx NOT NULL) get the names a new
  installation has.
- **Proven, on `kern_test`**, by comparing `pg_dump` output:
  - a fresh merged build equals the old one, except for those names;
  - the committed migrations, then `migrate` with the merged ones, equals a fresh merged build exactly;
  - SQLite builds, and now matches Postgres where it had drifted: leftover embedding columns, an old
    `SUSPENDED` status, a missing one-value check.
- **Packages that install on their own still do.** `kern/audit` and `kern/notifications` need nothing from
  platform, so they ask `MergedMigrations` only when it is installed (always, in the app). What the old files
  left to the application is still left to it: `audit_events.actor_id` → `users` only where `users` exists,
  `morphs()` for the notifiable columns, `Tenancy::column()` for documents' tenant column.
- **Dev** has all 163 committed migrations, so `make migrate` takes the already-built path: constraint
  renames on `counterparty_tags` (pkey, keys, NOT NULLs), `task_runs` and `ext_fx_rate_anomalies` (NOT NULLs),
  and the old names forgotten. It still waits for a yes.
- The data migrations' own tests went with them; a fresh database never needs them, an existing one already ran
  them. `TaxOsPurge`'s check counted `official_sources`, a name that no longer existed; it now counts
  `ext_official_sources`.

### Each workspace shows its own

Two levels, and both are needed:

- **Not installed: it does not exist.** Settings (above), AI tasks, permissions, notice kinds — and now roles.
  `config/access.php` declares only `SUPER_ADMIN` and `ADMIN` (with the core's permissions); TaxOS's packages
  give `ADMIN` theirs and create `ACCOUNTANT` and `VIEWER` as they declare their groups
  (`AccessCatalogue::declare(…, roles: […])`). A Companies-only installation has neither role; the purge
  deletes them (`rolesOwnedBy()`), and takes back what TaxOS gave `ADMIN`.
- **Installed, but another workspace's: not shown here.** `ShowTheActiveWorkspace` (web group, before Inertia,
  set on every request) tells the notice kinds, the settings and the access catalogue what belongs to the
  workspace a person is in; someone in no workspace sees only the core's. In the register: no TaxOS notice switch
  (deposit maturity…), setting, AI task, permission group or role (Accountant, Viewer) is listed, and a change to
  one is refused (422 / 404). Everything still applies and a TaxOS notice still arrives; a TaxOS role a person
  holds is kept when their roles are saved from the register — only what is shown and changed here.
- **Pages:** one Tasks screen shows the current workspace's tasks (the register's imports in Companies) —
  `/companies/imports` is gone. The register's API accounts and reference are an "API" section of the
  register's menu, at `/companies/api-access` (pages in `pages/companies/api-access/`). My account shows the taxpayers tile and the document
  guarantees only in TaxOS.
- The Companies register stays super-admin only, by design: it gets no role of its own.

**Users page speed.** Each account's email is sealed under its own DEK; the directory unwrapped them one KMS call
(and two lookups) per row. `SubjectDekService::preload()` now reads a page's wrapped keys at once
(`SubjectDekRepository::findMany()`) and unwraps them in one OpenBao batch (`UnwrapsDataKeysInBatch`, chunked like
the blind-index HMACs); a KMS without it unwraps one by one. Same lifetime as before: in this request's memory only.
~190 → ~65 ms per page in dev.

`ActiveWorkspaceContentTest`: notices, settings, AI tasks and roles per workspace, with the refusals; a hidden role
kept on save; nothing carried from one request to the next.

### The settings page shows only what is installed

- **A setting exists where its config path does** (`Kern\Platform\Settings\Services\InstalledSettings`), read
  at boot before the stored values are put over the config. A Companies-only installation has the AI provider,
  the browser worker and security settings; no FX, SPV, banks, documents, sources or legislation portal.
- **The page** lists only those, and no group left empty; the AI card hides the document reader's limits and the
  task list when they are absent, the browser card the request identity.
- **Saving** a group not installed is 404; a setting not installed in a group that is, 422.
- **A saved value of a package not loaded** stays in the database, for the day it is switched back on, and is not
  put into the config. The purge still deletes TaxOS's.
- **AI tasks** are declared by their packages (`AiTaskModels::declare()`), like permissions; the platform's
  `config/ai/tasks.php` is gone.
- The browser worker's timeout moved from the SPV group to Browser — it was never an SPV value, and a
  Companies-only installation would have shown an "SPV" card for it alone.

`tests/Feature/Workspaces/InstalledWorkspaceContentTest`: TaxOS has every setting and task; Companies alone, booted for
real, only the core's and none; the page and saving; the overlay keeping a value without applying it.

### What TaxOS owns, declared by its packages

- **Permissions:** `AccessCatalogue::declare()` takes the declaring package's provider. The purge takes the
  groups its packages declared (`groupsOwnedBy()`), not a list.
- **Settings:** a setting is TaxOS's when the config file it overrides ships in a TaxOS package
  (`Workspace::ownsConfig()`). That found `fx.*`, `spv.*`, `banks.*` and the AI settings of documents,
  statements and the ID card, which the old prefix list missed. The AI provider and the browser worker are the
  core's and stay.
- **Notices:** the kinds registered by a class in a TaxOS package (`Workspace::owns()`).

## Decisions

- **Drop, not roll back**, for TaxOS: two of its migrations are irreversible by design, and a purge is not an
  undo. Table ownership is read from the migration files (`MigrationTables`: `Schema::create`, SQL `CREATE
  TABLE`, `Schema::rename`, `SchemaRename::table`, rename lists). Any table it cannot place stops the purge.
- **`COMPOSE_FILE`, not Compose profiles**, for TaxOS's containers: each already has its own file, and the
  installer and update already manage that list.
- The `operations` permission group stays in platform: operations is core.

## Not done

- The installer's per-store question (S3 or local disk per workspace) — storage is still one S3 answer.
- Failed jobs of a purged workspace in Horizon's Redis are not deleted; they expire with Horizon's trimming.
- Step 5, two installations on one server.

## Tests

`tests/Feature/Workspaces/`:
- `InstalledWorkspacesTest`: parsing, and the purge-load refusals;
- `WorkspaceBootTest`: each combination booted for real, via `artisan route:list` with the variable set;
- `WorkspacePermissionsTest`;
- `NoKeyIntoAWorkspaceTest`;
- `WorkspaceSwitchTest`;
- `PurgeWorkspaceTest`: the refusals, and the full purge with faked disks — settings found by their config,
  notices by their package.

`tests/Feature/Platform/Database/MergedMigrationsTest`: the three states, the forgetting, the renames
(Postgres), every manifest naming only migrations that no longer exist with the forgetting last, and the real
merged migrations run on a database the old ones built (nothing recreated, the old names gone).
`NoKeyIntoAWorkspaceTest` also refuses a config file a TaxOS package shares with the core or Companies, since
that would make a core setting TaxOS's to purge.

Elsewhere:
- `RequireBootstrappedTest` (only TaxOS is held);
- `CheckSystemHealthCommandTest` (the scanner without TaxOS);
- `scripts/tests/install-optional-services.sh` (Companies-only installs nothing of TaxOS's).
