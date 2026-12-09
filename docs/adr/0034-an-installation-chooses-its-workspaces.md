# ADR 0034 — An installation chooses its workspaces: TaxOS, Companies, or both

**Status:** accepted — steps 1–4 built ([059](../handoff/059-operations-package.md), [060](../handoff/060-workspaces.md)); step 5 built (ADR 0035, [061](../handoff/061-router.md))
**Date:** 2026-12-07
**Concerns:** every package's service provider; `kern/tax-romania` (its operations engine moves out);
`kern/platform` (tenancy); the application's routes, shared
props and shell (`apps/api`); `compose.yaml` and `compose.services/*`; the installer and server commands
(`scripts/install.sh`, `scripts/workspace.sh`, formerly `scripts/companies.sh`, `docker/install/Makefile`); CI

## Context

ADR 0033 put the company register in this application as a second workspace beside TaxOS. Two things it did not
settle:

1. **The switch between workspaces is a link.** The shell infers the workspace from the address
   (`workspaceOf(url)`); every TaxOS page opens from inside Companies and the reverse. Switching changes the menu,
   not the context.
2. **TaxOS cannot be left out.** `COMPANIES_ENABLED` switches Companies off, but nothing switches TaxOS off: an
   operator who wants only the company register installs a taxpayer application with its document scanner,
   browser worker, embedding service and object store.

What was measured (2026-12-07), layer by layer:

- **Code.** `kern/companies` requires no other kern package (`composer.json`; no `use Kern\…` outside its own
  namespace). The shared core — `platform`, `audit`, `notifications` — has no reference to TaxOS in code; the
  mentions of `tax_subjects` in `audit` are comments, and deptrac holds the direction. `platform`'s tenancy
  already supports an installation without tenants (`Tenancy::table()` is null when `tenancy.table` is unset).
- **The operations engine lives in TaxOS.** Tasks, runs, the schedule registry, the Jobs and Tasks screens
  (`Kern\TaxRomania\Operations`, tables `scheduled_tasks`, `task_runs`; 8 routes) are inside `kern/tax-romania`,
  and its `OperationTask` enum names all 28 tasks of every package — Companies' eight, but also the core's own:
  `AUDIT_VERIFY_CHAINS`, `IDENTITY_PRUNE_SESSIONS`, `SYSTEM_HEALTH_WATCH`, `ACCESS_SYNC`. The application's
  schedule (`bootstrap/app.php`), `RemovePurgedModuleTraces`, the broadcast channels and the platform data
  screen read it. A Companies-only installation needs it, so it cannot stay in TaxOS.
- **FX (BNR rates) lives in TaxOS** (`Kern\TaxRomania\Fx`; tables `fx_sources`, `fx_rates`, `fx_rate_anomalies`,
  `fx_period_averages`; two tasks; 2 routes; the shared `currencies` prop). It depends only on `platform` and on
  `legislation`'s **source ledger** (`OfficialSourceRepository`, `SourceIngestionService`,
  `OfficialSourceRegistry` — the evidence store for every official file fetched). Companies does not use it
  today: SEAP keeps a contract change in its own currency, unconverted.
- **The source ledger lives in Legislation** (`official_sources`, `source_documents`,
  `source_document_versions`, renamed under `ext_` by a `tax-romania` migration), and is used by legislation,
  FX and investments. Laws are TaxOS; the ledger is not.
- **Database.** 125 tables: core 20 (`platform` 15, `audit` 2, `notifications` 3), Companies 28, TaxOS 76
  (`tax-romania` 54, `documents` 6, `legislation` 11, `investments` 5 — less what moves out below), and Laravel's `failed_jobs`. Foreign keys
  cross from TaxOS into core (`users`) and between TaxOS packages; none from core or Companies into TaxOS.
- **Routes.** 305 in all: `tax-romania` 102 (Wallet 36, Statement import 13, Subjects 12, SPV 9, Fiscal
  parameters 8, Operations 8, Rentals 6, Tax engine 5, Banks 3, FX 2), `platform` 46, `companies` 34,
  `legislation` 21, `documents` 16, `investments` 8, `notifications` 8, `audit` 2, Horizon 22, closures 39 (the
  page routes), and a few of the framework's and the application's own.
- **Containers and stores.**

  | Service | Used by | Workspace |
  |---|---|---|
  | `app`, `queue`, `scheduler`, `migrate`, `edge`, `certs` | everything | core |
  | `postgres`, `redis`, `reverb` | everything | core |
  | `openbao` | `platform` key management: system secrets, the blind index, data keys (ADR 0002; no other driver by design) | core |
  | `python-api` | `documents` (text extraction), `legislation` (embeddings) | TaxOS |
  | `browser-worker` | `legislation` (portal), `investments` (BVB history) | TaxOS |
  | `clamav` | `documents` (upload scanning) | TaxOS |
  | S3 / MinIO (outside the stack) | whichever store a disk setting points at: `documents` (objects, quarantine), the source ledger, `companies` evidence | none — every one is a disk setting |

  Every store is a Laravel disk named in the environment (`OBJECTSTORE_DISK`, `DOCUMENTS_QUARANTINE_DISK`,
  `SOURCES_STORAGE_DISK`, `COMPANIES_STORAGE_DISK`), and the local disk is one: no workspace needs an object
  store. Documents are encrypted in the application before they reach the disk (`EncryptedObjectStore`, a
  per-taxpayer data key held under OpenBao), so the disk only ever holds ciphertext.

## Decision

### 1. The installation lists its workspaces

`KERN_WORKSPACES=taxos,companies` — either one, or both — replaces `COMPANIES_ENABLED`. Read strictly at boot,
at least one, no default in package code. A workspace not listed loads no migration, route, command, schedule,
task, permission, shared prop or menu entry, and its containers do not start.

### 2. What is core, what belongs to a workspace

- **Core, always installed:** `kern/platform`, `kern/audit`, `kern/notifications`, and two packages extracted
  by this decision:
  - **`kern/operations`** — tasks, runs, the schedule registry, the Jobs and Tasks screens, out of
    `kern/tax-romania`. The single enum of every task goes: each package **declares its own tasks** to the
    registry from its service provider, as it already declares its permissions:

    ```php
    // a service provider's boot(TaskRegistry $tasks)
    $tasks->register(new OperationTask(
        key: 'fx.import_daily',
        command: 'kern:fx:import-daily',
        schedule: 'tax_romania.schedule.fx_import_daily', // the config value holding its cron
    ));
    ```

    The registry is sealed once the application has booted: no row, request or config value can add a
    task or change a task's command. `kern/operations` declares the core's four; `kern/tax-romania`
    declares TaxOS's own and those of `kern/legislation` and `kern/investments`; the application declares
    `kern/companies`' (`App\Companies\CompaniesTasks`), so none of those packages needs `kern/operations`.

    The core's own tasks (audit chains, session pruning, health, access sync) are declared by the core. A
    package not loaded declares nothing, so its tasks do not exist there. Task keys and tables
    (`scheduled_tasks`, `task_runs`) keep their values; only queued jobs carry the old enum's class name, so the
    move is deployed with the queue empty — the server commands already refuse while a task runs.
- **TaxOS:** `kern/tax-romania` (without operations), `kern/documents`, `kern/legislation`, `kern/investments`,
  and the application's TaxOS pages. **FX stays in `kern/tax-romania`**, with its proof in Legislation's source
  ledger, exactly as today: every rate names the BNR file it came from, which is what lets a tax figure say
  which file it used.
- **Companies:** `kern/companies` and the application's Companies pages. It carries no FX: SEAP keeps a value
  in its own currency, unconverted.

### 3. Database

A workspace's tables are its packages' migrations, loaded only when it is listed. The rule deptrac already
keeps for code holds for the schema: **no foreign key from core or Companies into TaxOS**, checked by a test that
reads the migrations. An existing installation keeps its tables when a
workspace is switched off; the purge (`make workspace-purge`) drops them, as `companies-purge` does today.

*As built:* the rule had one exception when this was written — `kern/audit`'s own migration added
`audit_events.subject_id` and `audit_chain_heads.subject_id` → `tax_subjects`. Those keys are now added and
dropped by `kern/tax-romania` (`2026_09_08_703000_add_the_keys_into_tax_subjects`). TaxOS's purge drops its
tables directly rather than rolling its migrations back. It names its tables from its migration files
(`App\Workspaces\MigrationTables`) and refuses, before deleting anything, any table no migration is found to
make and any key into TaxOS from outside the audit tables.

*Migrations merged:* the core's and TaxOS's 163 migrations are one per table in its final state since
[060](../handoff/060-workspaces.md) — no renames, no irreversible steps, `kern_unaccent` created under its own
name. A database the old ones built keeps its tables (`Kern\Platform\Database\MergedMigrations`).

### 4. Routes, controllers, shared props, shell

- The page routes split into one group per workspace (`routes/web.php` has TaxOS as one flat `auth` group
  today); API routes likewise. A workspace not installed has no routes at all: its addresses are 404, as
  Companies' are when off.
- Shared routes stay outside both: sign-in, account, settings, audit, jobs, tasks.
- *Amended:* user administration (`/admin/users`, `v1/admin/users*`, `v1/admin/access`) is TaxOS's, not shared.
  The people it administers — accountants, viewers, the roles they hold on taxpayers — exist only there. A
  register alone has its operator, made on the server (`kern:admin:create`), and programs with API keys, so it
  has no such page and no such routes. `kern/platform` ships the controllers and a route class
  (`UserAdministrationRoutes`) the application mounts inside TaxOS's group.
- `HandleInertiaRequests` shares `subjects`, `filingDeadline`, `currencies` and `documents` only with TaxOS
  installed; the installed workspaces are shared, so the shell knows them without guessing.
- With one workspace installed there is no switcher; `/` and the redirect after sign-in go to its home.

### 5. Switching is a change of context, not a link

With both installed, the active workspace is **session state**:

- `POST /workspace/{name}` switches: it checks the user may enter it, stores it, and opens its home.
- A middleware on each workspace's route group answers an address outside the active workspace with a redirect
  to the active one's home and a note saying how to switch — a bookmark or the browser's history cannot carry
  a user across without switching.
- The menu, the phone bar, notifications, the queue indicator and the taxpayer selector are the active
  workspace's; the shared pages (account, settings) open from either.
- An API call outside the active workspace has no page to be sent to: it is refused with 409, naming the
  workspace it belongs to.
- Who may enter which workspace stays a permission (today SUPER_ADMIN alone for Companies). A role per
  workspace (a Companies-only administrator) can follow without changing this mechanism.

### 6. Containers and the installer

- `python-api`, `browser-worker` and `clamav` become a Compose profile started only with TaxOS installed.
  *As built:* not a profile but the mechanism already there — each is its own `compose.services/*.yaml` in
  `COMPOSE_FILE`; the installer leaves them out without TaxOS, `workspace-on|off NAME=taxos` adds and removes
  them (unless `.env` points at one elsewhere).
- The installer asks where each store goes — an S3 endpoint or the local disk — for whichever workspaces are
  installed. On the local disk the files live in the `app_storage` volume, which the backup then has to
  include. *Not built:* object storage is still asked once, as S3, for every installation.
- `install.sh` asks which workspaces to install. `make companies`, `companies-off` and `companies-purge` become
  `make workspace-on|off|purge NAME=…`, with the same guards: each refuses while a task runs, migrates as the
  database owner, recreates the workers and syncs the permissions.

### 7. Isolation means installing twice

Two workspaces that must not share a database, storage, secrets, users or a domain are **two installations**
from the same release — not one installation holding several databases. Separate databases inside one
installation would make every connection, migration, queued job, scheduled task, sign-in and backup ask
"whose?", for what two installations already give.

Two installations on the same server collide only on ports 80 and 443. How they share them — a small router in
front that forwards by name, each installation keeping its own edge and certificates — is decided separately,
after this one is built.

### 8. Security does not change

What decides who sees what, and how data is encrypted, is not moved by this decision:

- **Access.** Roles and permissions (`kern/platform`), each package's policies, the 404 for a module a user
  may not see (`conceal-without:`) and the taxpayer scoping (`ScopedToTenant`, a user sees only the taxpayers
  they belong to) stay where they are. The workspace switch adds a check in front of them and replaces none.
  The only access code that moves is the operations screens', with their permissions (`operations.view`, the
  module a task belongs to) and their tests.
- **Encryption in the database.** Field encryption and the blind index are `kern/platform`'s, keyed under
  OpenBao; nothing of them moves, and no table is renamed.
- **Encryption of files.** Unchanged, and indifferent to the disk (§ Context, Containers and stores).
- **Task registration** happens only in code, from service providers at boot — never from the database or a
  request — so the Tasks screen runs nothing that was not declared by an installed package.
- **Guards for the move itself:** a snapshot of every route with its middleware, taken before the regrouping
  and compared after (same routes, same middleware, plus the workspace check); deptrac and the schema rule
  (§3); the full suite on both databases; a pentest aimed at route exposure, task registration, workspace
  bypass and storage paths.

## Consequences

- An operator can install the company register alone, without the document pipeline, the browser worker or
  the embedding service: about half the containers. No installation needs S3.
- `kern/tax-romania` stops being the place every package registers its tasks in; adding a package no longer
  means editing a TaxOS enum.
- One extraction (`kern/operations`) moves code, tables and tests across packages; table names stay, so data
  does not move.
- CI boots three ways — TaxOS only, Companies only, both — and checks that an absent workspace's addresses are
  404 and its classes are never loaded.

## Build order

1. `kern/operations` out of `kern/tax-romania`, with tasks declared per package.
2. `KERN_WORKSPACES`: providers, routes, shared props, the schema rule, the three-way CI.
3. The shell and the session workspace switch (§5).
4. The Compose profile and the installer questions; the `make workspace-*` commands.
5. Two installations on one server — built as ADR 0035.

## Open

- The role per workspace (a Companies-only administrator): wanted, not needed for this decision.
- Exchange rates for Companies (a key API data set, or lei shown beside a SEAP value in another currency): not
  decided. Either FX and the source ledger move out of TaxOS into packages of their own, or Companies keeps a
  smaller variant of its own — daily BNR rates in a table, without the proof store. Decided when it is needed.
