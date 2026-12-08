# ADR 0033 — Companies get a workspace, a public site and accounts of their own, inside this application

**Status:** accepted — steps 1 and 2 built (2026-12-06, handoff 058); steps 3 and 4 open
**Date:** 2026-12-06
**Concerns:** `kern/companies` (ADR 0032); the application shell (`apps/api`, `AppShell.tsx`); `kern/platform`
(permissions); `kern/tax-romania` (the Tasks screen); the server commands (`docker/install/Makefile`,
`scripts/`); the edge (`docker/caddy/Caddyfile`); the SICAP.ai site, which this retires

## Context

ADR 0032 made the public record of Romanian companies a package of its own. Inside this installation it is
hosted, not used: TaxOS's own work (tenants, taxpayers, the wallet, declarations) never reads company data. What
the package puts here today:

| Where | Who uses it |
|---|---|
| `/api/v1/companies/{cui}`, `/procurement…`, `/places`, `/cases`, `/summary` | only the SICAP.ai site, a separate Next.js app calling over HTTP |
| `/api/v1/companies/status`, admin page "Companies" | TaxOS administrators: import status and evidence |
| the import tasks (reference data, ONRC, accounts, SEAP, ANAF refresh) | TaxOS operations |

The public site is a second application with its own API client, TypeScript copies of the JSON, its own fetch
cache, and five or six HTTP calls per company page. It started from third-party code, is not versioned, and is
not committed.

A separate Laravel application was weighed: it isolates the imports and the public traffic, but duplicates the
login, the task engine, Horizon, the settings screen and the shell — everything TaxOS already has and runs.

What is wanted:

1. The company data managed **from the same installation**, without a taxpayer in the way — a place of its own
   in the admin, not a page among TaxOS's.
2. **The public site served by this application**, reading the database directly, readable by search engines,
   on a domain of its own.
3. **Accounts of the company data** — visitors who sign in, and programs with an API key — with
   per-account limits, and **no contact with TaxOS's users**, tenants or taxpayers.
4. The module **switched on, off, or removed entirely** by the operator, with one command each — the way the
   installation's own domain and its optional parts (`make logos`) are set today.

## Decision

### 1. One application, two workspaces

The sidebar gets a **workspace switcher**: *TaxOS* and *Companies*, each its own menu.

- **TaxOS** is today's menu, unchanged, with its taxpayer selector.
- **Companies** has no taxpayer selector — nothing in it belongs to one. Its menu: *Overview* (today's status
  page: the reference data card, each source, evidence downloads), *Imports* (the Tasks screen, the companies
  tasks only), *Companies* (search, a company's page), *Procurement* (contracts, direct acquisitions, CPV),
  and later *API access* (plans, limits, accounts, keys, usage).
- The switcher shows only to someone who can see both. Someone who can see only Companies lands in it and
  never sees TaxOS's menu. With the module off, nobody sees Companies.

Both workspaces share one login, one session, one Horizon, one task engine and one set of panel components.

### 2. Permissions

| Action | Who |
|---|---|
| Switch the module on, off, or remove it; set its domain | the server's operator, with `make` (§3) — not a permission |
| See the Companies workspace | `companies.view` (**new**) |
| Run a companies import | `operations.run` (exists) |
| Manage plans, limits, accounts and keys | `companies.manage` (**new**) |

The admin "Companies" page moves from `operations.run` to `companies.view`: seeing the record is not running
an import. Both new permissions are declared by `kern/companies` itself, added to the catalogue only while the
module is on, and granted to **`SUPER_ADMIN` alone** (through its `*`): no other role sees anything of the
companies, the switcher included.

### 3. The operator switches the module with three commands

The module's state lives in `apps/api/.env`, written by server commands — never by the web application, and
never in the Settings screen, so `kern/platform`'s settings know nothing of companies.

> **Since [ADR 0034](0034-an-installation-chooses-its-workspaces.md):** these commands are
> `make workspace-on|off|purge NAME=companies` and `COMPANIES_ENABLED` is replaced by `KERN_WORKSPACES`. The
> public domain in the table below was never built.

| Command | What it does | The data |
|---|---|---|
| `make companies` | asks the public domain and how its certificate is proved (§4); writes `COMPANIES_ENABLED=true`, `COMPANIES_PUBLIC_DOMAIN` and the edge's list of names; runs `make migrate`; recreates `app`, `queue`, `scheduler` and the edge | the tables are created, empty |
| `make companies DOMAIN=…` | the same, to change the domain | kept |
| `make companies-off` | writes `COMPANIES_ENABLED=false`, takes the domain off the edge, recreates the same services | **kept** — switching on again restores it all |
| `make companies-purge` | removes the module and everything it holds, after typed confirmation | **gone** |

- **The package's migrations load only while the module is on** (`loadMigrationsFrom` behind
  `companies.enabled`). Off, `make migrate` and `make update` neither create nor change a companies table; on,
  they apply its new migrations with the rest. `make companies` migrates as part of enabling.
- **Migrations are never run from the UI.** The web application connects as a role that cannot create or
  alter tables; only the `migrate` service connects as the owner. A button that migrated would need the web role
  to own the schema, and any fault in the web application could then drop a table. `make` is the operator at the
  server, through the same `migrate` service.
- With the module off, the workspace is hidden, the public domain is not served, and the companies tasks are
  neither listed nor scheduled.
- On first enabling, the Overview says what comes next: *run "Import date de referință" first*, with a link to
  the task — every other import refuses to run until it has (ADR 0032, `ReferenceData`).

**`make companies-purge`** is the one irreversible command, so it states what it will delete (the tables with
their row counts, the evidence files, the accounts and their keys) and continues only when `delete companies`
is typed. It refuses while a companies import is running. Then, in order:

1. it switches the module off, as `companies-off` does, so nothing new is written while it cleans;
2. it drops the tables **through the migrations**, as the database owner (`migrate:reset` on the package's
   migration path): each migration's `down()` drops its tables and Laravel removes its rows from `migrations`,
   so a later `make companies` starts from nothing;
3. it deletes the evidence: every object under the companies storage prefix, and the local download folder;
4. it deletes what the module left outside its own tables: its accounts' and services' API keys, the `companies.view` and
   `companies.manage` grants, and the `companies.*` task-run history;
5. it reports what it removed.

It never touches `kern_unaccent` or `pg_trgm` (`kern/legislation`'s), any other package's `ext_` tables, or
TaxOS's users.

### 4. The public site: its own domain, certificates at startup

- `make companies` asks the domain and writes `COMPANIES_PUBLIC_DOMAIN=companies.example.ro`. Laravel serves a route
  group on that host only, with its own layout, no login, per-IP rate limits (as `/v1/public/companies` has
  today), and none of the application's routes: `companies.example.ro/admin` is a 404.
- The edge serves it by listing it beside the application's own name: `KERN_EDGE_SITE="app.example.ro,
  companies.example.ro"`. Caddy obtains and renews a Let's Encrypt certificate for each listed name **at startup**. The
  questions are the installer's own (`scripts/install.sh`), shared rather than copied: the domain, an email for
  the certificate authority, and whether it sits behind Cloudflare's proxy — then a token, scoped to
  Zone:DNS:Edit and Zone:Zone:Read.
- **One DNS proof for every name.** `KERN_EDGE_ACME_DNS` is a global edge option, so with Cloudflare the one
  token (`KERN_EDGE_DNS_TOKEN`) must cover **both** zones; the command says so and checks it. Where one domain is
  behind Cloudflare and the other is not, the command writes a `tls` block for the companies domain alone
  instead.
- **Not on demand.** On-demand TLS would let the domain change without a restart, at the price of Caddy asking
  the application about every name it has no certificate for — the first visit, and every name a scanner tries.
  The domain changes rarely; a static list has no such traffic and one moving part fewer.
- The Overview shows the domain read-only, saying it is set with `make companies`.
- The login cookies of the application are never sent to the public domain: a cookie belongs to its domain,
  so even a fault in the public site cannot act as a logged-in TaxOS user.
- Until a domain is chosen, the same group can run under a path of the application's own domain; moving it to a
  domain is `make companies DOMAIN=…`.

### 5. The public site is server-rendered, not Inertia

The admin stays on Inertia React. The public site does not: its pages are read-only, and being found by search
engines is much of their point, which in Inertia means a Node SSR process beside PHP. Server-rendered
templates give finished HTML natively, with no extra process, and make full-page caching straightforward.

- **Blade, with Livewire where a page is interactive** (filters, search as you type), is the proposal; plain
  Blade with a little Alpine is the alternative if Livewire's round trips are not wanted. *Open — decided before
  the first page is ported.*
- The SICAP.ai pages are **redesigned**, not copied: home, company, contract, direct acquisition, search, CPV,
  locality. Their Tailwind tokens carry over; their React components do not.
- Pages read through the package's own queries (`CompanyProfile`, `ProcurementRecords`, …), the same ones the
  JSON API answers from — one query layer, two renderings.
- When the last page is live, the Next.js site and the `/v1/public/companies` API it called are removed.

### 6. Accounts of their own: signed in by an emailed link, limited by plans

TaxOS's `User` is the only account model (BLUEPRINT §5.1). The companies package adds a second, **deliberately
and only for its own data**:

| | TaxOS users | Companies accounts |
|---|---|---|
| Table | `users` | `companies_accounts` (in the package) |
| Sign-in | `web` guard — password, MFA | `companies` guard — **no password**: a one-time link sent by email |
| Holds | name, roles, tenants, … | **the email address only** |
| Reaches | tenants, taxpayers, the wallet, … | company and procurement data only |

A visitor is limited; signing in lifts the limit; a signed-in account may create its own API keys:

| Who | Company pages | API |
|---|---|---|
| Anonymous | a number of distinct companies a day, counted per IP address | none |
| Signed in | as its plan allows — the first plan, *Registered*, is unlimited | keys it creates itself, limited by its plan |
| A service (SICAP.ai, until the public site replaces it) | — | a **service key**, created by `SUPER_ADMIN` in the admin |

- **Signing in.** The visitor gives an email address; a link valid for minutes and for one use is mailed to it;
  following it signs in, creating the account on first use. The link's token is stored only as a hash. The
  answer to the request never says whether the address has an account, and requests are limited per address and
  per IP. There is no password to steal, reset or reuse.
- **Plans** (`companies_plans`) are named sets of limits — company pages a day, API requests a minute and a day,
  whether exports are allowed — each with a price for display. One plan is the default for new accounts. Paid
  plans are plans like any other; an account's plan is changed in the admin. Charging for them is not part of
  this decision.
- **Every limit is edited in the admin**: the anonymous allowance, and each plan's. None is in `.env`. Over a
  limit the answer is `429` with `Retry-After`; on a page, a prompt to sign in.
- **API keys** are Sanctum's: shown once, stored hashed, revocable, `Authorization: Bearer …`. Accounts create
  and revoke their own. The admin lists every key with its owner and last use and can revoke any, but never
  creates one for an account. Service keys are the exception, made in the admin for this installation's own
  programs, and listed apart.
- **Usage** is counted per account per day, so the admin shows who uses what.
- **Deleting an account** is the account holder's own action: its keys are revoked and its row and usage
  removed. Nothing else is held to remove.
- **Every change is audited**: plans, limits, an account's plan or block, every key created or revoked. The
  package emits events; the application writes them to the audit chain, so `kern/companies` never imports
  `kern/audit`.
- An account can never sign in to TaxOS, and a TaxOS user is never an account: different tables, different
  guards, no shared session. The emailed link signs in on the public domain only.

## Consequences

- One installation, one deploy, one login and one task engine serve the tax application, the company data's
  administration and its public site. A second Laravel application is not built.
- The public site reads the database directly: one request per page instead of five or six HTTP calls, and no
  API client or duplicated types to keep in step.
- Public traffic reaches the same application as private tax data. The separate domain, its own route group
  and middleware, per-IP limits and domain-bound cookies keep them apart; it remains a larger target than a
  separate application would be. The heavy imports keep sharing the database and the workers, as today.
- Two UI technologies live in one repository: Inertia React for the admin, Blade/Livewire for the public site.
- BLUEPRINT §5.1 gains a documented exception: a second authenticatable model, confined to `kern/companies`,
  holding an email address and nothing else.
- Neither the module's state nor its domain is editable from the UI; both are the operator's, at the server,
  and shown read-only.
- Removing the module is complete and deliberate: `make companies-purge` leaves no table, migration row,
  file, token or grant behind.

## What changes where

| Where | What changes | Step |
|---|---|---|
| `packages/platform` | a way for a package to add its permissions to the catalogue; the companies ones stay in `kern/companies` | 1 |
| `apps/api` | the workspace switcher and the Companies menu (`AppShell.tsx`, i18n); the Companies workspace behind `companies.view` (`/admin/companies` removed); later, `/v1/public/companies` and its rate-limit configuration removed | 1, 3 |
| `apps/api` (audit) | listeners writing the package's events to the audit chain | 2 |
| `packages/tax-romania` | the companies tasks hidden and unscheduled while the module is off; the Tasks screen filtered to them for *Imports* | 1 |
| `packages/companies` | `companies.enabled` and `public_domain` in its config; migrations loaded only when enabled; the public route group, layout and pages; accounts, the emailed sign-in, plans and limits, usage, the `companies` guard, API and service keys, the admin's API screens; its own permissions; the purge's application half (an artisan command `make` calls) | 1–4 |
| `docker/install/Makefile`, `scripts/` | `make companies`, `companies-off`, `companies-purge`; the domain and certificate questions shared with the installer | 1 |
| `docker/caddy` | nothing — `KERN_EDGE_SITE` already takes a list; a per-domain `tls` block only in the mixed Cloudflare case | 2 |
| SICAP.ai (outside the repository) | retired | 3 |

Not touched: `documents`, `investments`, `legislation`, `notifications`. (`audit` gained one contract, see *As built*.)

The public site and the accounts live in `kern/companies`, not in the application, so a standalone install of
the package (ADR 0032) has them too. The package gains `laravel/sanctum`, and `livewire/livewire` if §5 settles
on it. The emailed sign-in needs no package: a signed, single-use token and the mailer the application has.

## Build order

1. The three `make` commands and the package's half of them; the permissions; the workspace switcher and the
   Companies menu around the existing status page; the companies tasks hidden while the module is off.
2. Accounts, plans and limits edited in the admin, API and service keys with usage, the audit events; SICAP.ai
   moved onto a service key and the anonymous `/v1/public/companies` API removed.
3. The public route group on `COMPANIES_PUBLIC_DOMAIN`, its layout, the emailed sign-in, *My account* (keys,
   usage, delete) and the anonymous allowance, with one page (a company's) end to end — after choosing Livewire
   or plain Blade.
4. The remaining pages; then the Next.js site and its service key are removed.

## As built (steps 1 and 2)

What was built, and where it departs from the text above:

- **`make companies` asks no domain yet.** The domain and certificate questions (§4) arrive with the public site
  (step 3); until then the command switches, migrates, restarts and syncs the permissions. The three commands
  are `scripts/companies.sh`; each refuses while any task is running (`kern:operations:running`).
- **No special "service key".** A program is a *service account* an administrator names in Companies → API
  access, puts on a plan and gives keys to; SICAP.ai is one such account, nothing in the code names it. The
  admin never makes a key for a *person* account (step 3).
- **The key API is `/api/v1/data/companies`**, mounted outside the web group (`routes/companies-api.php`):
  no session, no cookie, no CSRF exception. The anonymous `/v1/public/companies`, its limiter, its settings and
  `ConfiguredRateLimit::perIp()` are removed; the CSRF exception was removed before step 1.
- **Keys do not expire**; they work until revoked, or until the account is blocked or deleted. A request over a
  plan's limit is answered 429 and not counted. The day limit is the calendar day the usage columns count.
  Invalid keys are limited per address (`COMPANIES_API_FAILED_KEYS_PER_MINUTE`).
- **The Jobs screen** keeps a companies task's queued job for everyone with `operations.view` (taking it out
  would break Horizon's paging) but blanks its error line for anyone who may not see the module.
- **Every change to API access asks for the password or code again** (`verify-recent`) and is audited through
  `ApiAccessChanged` → `App\Companies\RecordApiAccessChange`, inside the change's transaction.
- **SUPER_ADMIN alone sees the module**, everywhere: the routes (`companies.view`, `companies.manage`), which
  answer **404** to anyone else, signed in or not (`conceal-without:`), as they do with the module off — a 403
  would confirm it is installed; the
  Tasks screen, the task runs and the running-task indicator (`TaskModules`); the permission matrix (a group
  whose `<group>.view` the reader lacks is left out); the permissions shared with the interface (intersected
  with what the catalogue declares, so a switched-off module's grants draw nothing); and the audit trail —
  `kern/audit` gained `RestrictedAuditLines`, which the application binds to `HideCompaniesAuditLines`.
- **The purge** drops the accounts, plans, keys and usage with the rest of the module's tables (they are its
  own, through its migrations); the application listener removes the two permissions and the companies task
  history. The audit chain keeps its lines.
- **Not yet**: the anonymous allowance and its admin setting, person accounts, the emailed sign-in and
  *My account* — all with the public site (step 3).

## Open

- Livewire or plain Blade for the public site (§5).
- The public domain's name, and whether the site starts under a path until it is bought.
