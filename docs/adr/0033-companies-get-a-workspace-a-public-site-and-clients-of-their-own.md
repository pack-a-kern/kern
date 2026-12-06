# ADR 0033 — Companies get a workspace, a public site and clients of their own, inside this application

**Status:** proposed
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
3. **Clients of the company data** — API consumers now, perhaps accounts on the public site later — with
   per-client limits, and **no contact with TaxOS's users**, tenants or taxpayers.
4. The module **switched on, off, or removed entirely** by the operator, with one command each — the way the
   installation's own domain and its optional parts (`make logos`) are set today.

## Decision

### 1. One application, two workspaces

The sidebar gets a **workspace switcher**: *TaxOS* and *Companies*, each its own menu.

- **TaxOS** is today's menu, unchanged, with its taxpayer selector.
- **Companies** has no taxpayer selector — nothing in it belongs to one. Its menu: *Overview* (today's status
  page: the reference data card, each source, evidence downloads), *Imports* (the Tasks screen, the companies
  tasks only), *Companies* (search, a company's page), *Procurement* (contracts, direct acquisitions, CPV),
  and later *API access* (clients, plans, tokens, usage).
- The switcher shows only to someone who can see both. Someone who can see only Companies lands in it and
  never sees TaxOS's menu. With the module off, nobody sees Companies.

Both workspaces share one login, one session, one Horizon, one task engine and one set of panel components.

### 2. Permissions

| Action | Who |
|---|---|
| Switch the module on, off, or remove it; set its domain | the server's operator, with `make` (§3) — not a permission |
| See the Companies workspace | `companies.view` (**new**) |
| Run a companies import | `operations.run` (exists) |
| Manage clients, plans and tokens | `companies.manage` (**new**) |

The admin "Companies" page moves from `operations.run` to `companies.view`: seeing the record is not running
an import.

### 3. The operator switches the module with three commands

The module's state lives in `apps/api/.env`, written by server commands — never by the web application, and
never in the Settings screen, so `kern/platform`'s settings know nothing of companies.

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
their row counts, the evidence files, the clients and their tokens) and continues only when `delete companies`
is typed. It refuses while a companies import is running. Then, in order:

1. it switches the module off, as `companies-off` does, so nothing new is written while it cleans;
2. it drops the tables **through the migrations**, as the database owner (`migrate:reset` on the package's
   migration path): each migration's `down()` drops its tables and Laravel removes its rows from `migrations`,
   so a later `make companies` starts from nothing;
3. it deletes the evidence: every object under the companies storage prefix, and the local download folder;
4. it deletes what the module left outside its own tables: its clients' Sanctum tokens, the `companies.view` and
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

### 6. Clients of their own, with Sanctum and plans

TaxOS's `User` is the only account model (BLUEPRINT §5.1). The companies package adds a second, **deliberately
and only for its own data**:

| | TaxOS users | Companies clients |
|---|---|---|
| Table | `users` | `companies_clients` (in the package) |
| Guard | `web` — session, MFA | `companies` — Sanctum tokens; a session login on the public domain later, if wanted |
| Reaches | tenants, taxpayers, the wallet, … | company and procurement data only |
| Managed by | administrators | holders of `companies.manage`, in *API access* |

- **Plans** (`companies_plans`: requests per minute, per day, whether exports are allowed) are assigned to
  clients. A named rate limiter reads the client's plan; over the limit the answer is `429` with
  `Retry-After`. Usage is counted per client per day, so the screen shows who uses what; billing can be built
  on it later.
- **Tokens** are Sanctum's: shown once, stored hashed, revocable; deactivating a client stops every token it
  has. `Authorization: Bearer …` on the public domain's `/api/v1/...`.
- Anonymous visitors to the public site keep the per-IP limits.
- A client can never sign in to TaxOS, and a TaxOS user is never a client: different tables, different
  guards, no shared session.

## Consequences

- One installation, one deploy, one login and one task engine serve the tax application, the company data's
  administration and its public site. A second Laravel application is not built.
- The public site reads the database directly: one request per page instead of five or six HTTP calls, and no
  API client or duplicated types to keep in step.
- Public traffic reaches the same application as private tax data. The separate domain, its own route group
  and middleware, per-IP limits and domain-bound cookies keep them apart; it remains a larger target than a
  separate application would be. The heavy imports keep sharing the database and the workers, as today.
- Two UI technologies live in one repository: Inertia React for the admin, Blade/Livewire for the public site.
- BLUEPRINT §5.1 gains a documented exception: a second authenticatable model, confined to `kern/companies`.
- Neither the module's state nor its domain is editable from the UI; both are the operator's, at the server,
  and shown read-only.
- Removing the module is complete and deliberate: `make companies-purge` leaves no table, migration row,
  file, token or grant behind.

## What changes where

| Where | What changes | Step |
|---|---|---|
| `packages/platform` | the two permissions, `companies.view` and `companies.manage`, in `config/access.php` — nothing else | 1 |
| `apps/api` | the workspace switcher and the Companies menu (`AppShell.tsx`, i18n); `/admin/companies` behind `companies.view`; later, `/v1/public/companies` and its rate-limit configuration removed | 1, 3 |
| `packages/tax-romania` | the companies tasks hidden and unscheduled while the module is off; the Tasks screen filtered to them for *Imports* | 1 |
| `packages/companies` | `companies.enabled` and `public_domain` in its config; migrations loaded only when enabled; the public route group, layout and pages; clients, plans, usage, the `companies` guard, Sanctum tokens, plan-based limits; the purge's application half (an artisan command `make` calls) | 1–4 |
| `docker/install/Makefile`, `scripts/` | `make companies`, `companies-off`, `companies-purge`; the domain and certificate questions shared with the installer | 1 |
| `docker/caddy` | nothing — `KERN_EDGE_SITE` already takes a list; a per-domain `tls` block only in the mixed Cloudflare case | 2 |
| SICAP.ai (outside the repository) | retired | 3 |

Not touched: `audit`, `documents`, `investments`, `legislation`, `notifications`.

The public site and the clients live in `kern/companies`, not in the application, so a standalone install of
the package (ADR 0032) has them too. The package gains `laravel/sanctum`, and `livewire/livewire` if §5 settles
on it.

## Build order

1. The three `make` commands and the package's half of them; the two permissions; the workspace switcher and the
   Companies menu around the existing status page; the companies tasks hidden while the module is off.
2. The public route group on `COMPANIES_PUBLIC_DOMAIN`, its layout and limits, with one page (a company's)
   end to end — after choosing Livewire or plain Blade.
3. The remaining pages; then the Next.js site and `/v1/public/companies` are removed.
4. Clients, plans, Sanctum tokens, limits and usage, and the *API access* page.

## Open

- Livewire or plain Blade for the public site (§5).
- The public domain's name, and whether the site starts under a path until it is bought.
