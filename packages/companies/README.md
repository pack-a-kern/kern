# kern/companies

The public record of a Romanian company, keyed by **CUI** (fiscal code): its identity and standing, its
yearly accounts, the public contracts it wins, its live VAT and activity status, and the count of its court
cases — each fact kept beside the official source it was read from. The data is global reference data: the
same for everyone, owned by no tenant, in `ext_` tables (the precedent is `kern/investments`, ADR 0025). A
tenant's taxpayer *links* to a company row by CUI; it does not own it.

The design is recorded in **ADR 0032** (`docs/adr/0032-companies-are-a-package-of-their-own.md`).

## What it keeps — and what it does not

| Table | What it holds | Source |
|---|---|---|
| `ext_companies` | one row per company: identity, legal form, standing, principal CAEN, place (names + SIRUTA codes), address | ONRC open data / ANAF |
| `ext_company_tax_status` | live VAT / cash-VAT / split-VAT / inactivity / e-Invoice standing, one snapshot per CUI | ANAF v9 |
| `ext_company_financials` | yearly accounts (bilanț): turnover, result, assets, liabilities, equity, employees | Ministry of Finance |
| `ext_company_procurement` | public contracts (direct acquisitions + tenders) with CPV, authority, value | SEAP open data + e-licitație API |
| `ext_company_procurement_stats` | the per-CUI procurement roll-up a profile reads instead of scanning the millions | derived |
| `ext_company_cases` | court cases — **non-personal facts only**: case number, court, subject, stage, party *count*, the company's own role | portal.just.ro |
| `ext_siruta` | the territorial nomenclature (county → locality → sector) | INS SIRUTA (data.gov.ro) |
| `ext_company_caen` | every activity a company is *authorised* for (the many side; principal is on `ext_companies`) | ONRC `OD_CAEN_AUTORIZAT` |
| `ext_caen_codes` | the activity nomenclature, Rev.2 and Rev.3 side by side | ONRC `N_CAEN` |
| `ext_caen_correspondence` | the Rev.2 ↔ Rev.3 mapping | INS (loaded from a file) |
| `ext_company_source_runs` | the ingestion ledger: every run of every source — when, outcome, rows, which file, evidence | — |

**No people.** There is deliberately no table of administrators, shareholders or other natural persons.
That data has no free, lawful public source (only the paid ONRC RECOM feed), and it is the GDPR gate. The
courts' portal is read for the *count* of parties and the company's own procedural role; the parties'
names, which are natural persons, are read only to resolve that role and are then dropped — never stored.

## How it runs: embedded and standalone

The package depends on no concrete service. What it fetches with and what it writes raw answers to are two
contracts:

- `Kern\Companies\Contracts\HttpFetcher` — with a streaming `download()` for large files.
- `Kern\Companies\Contracts\ObjectStore` — with a streaming `putFile()` for large evidence.

Standalone, the service provider binds them to framework-native implementations: an allow-listed fetcher
over Laravel's HTTP client (`AllowlistedHttpFetcher`), and a disk-backed store over the filesystem
(`DiskObjectStore`). Embedded in TaxOS, the installation rebinds them to fetch through its own allow-listed
fetcher and store on its object storage (MinIO/S3) — by pointing `COMPANIES_STORAGE_DISK` at that disk, or
by rebinding the contract. **Nothing in the package names a binding**, so `kern/legislation` and
`kern/platform` are dev-only dependencies, never imported from `src/`.

**Big files never sit in memory.** The ONRC company dump is ~650 MB and the Ministry of Finance file is
tens of MB; both are streamed to a temporary file, kept verbatim as evidence (streamed into the store), and
read a row at a time (CSV through `fgetcsv`, XLSX/ODS through OpenSpout's streaming reader). Nothing bulk
runs inside a web request — ingestion is the one daily watcher and the artisan commands, on a worker. A web
request only ever reads the package's own tables.

Reads are built to be fast: CUI lookups hit the unique key; name search reads a `pg_trgm` trigram index on
Postgres (and a plain case-folded `LIKE` on the SQLite test lane); a profile is assembled with one query
per part — never a query per contract — and procurement totals come from the small per-CUI roll-up row.

## Install

The monorepo wires packages with a path repository, so no registry is involved.

1. Add the path repository and require the package in the application's root `composer.json`:

   ```json
   {
     "repositories": [{ "type": "path", "url": "packages/*" }],
     "require": { "kern/companies": "@dev" }
   }
   ```

2. `composer update kern/companies` — the provider is auto-discovered. The package needs the PHP
   extensions `ext-dom`, `ext-xmlreader` and `ext-zip` (OpenSpout reads XLSX through them); a standard
   Laravel PHP image has them.

3. Copy the variables from `.env.example` into the application's environment (TaxOS collects them with
   `php artisan kern:env`). **Every value is required and has no default in code**: a missing or malformed
   one fails at first use, naming the variable (ADR 0017).

4. `php artisan migrate` creates the `ext_*` tables. On Postgres the trigram indexes need `kern_unaccent`
   and `pg_trgm`, which `kern/legislation` installs; standalone, install them before migrating.

## Configuration

All configuration is environment-only; see `.env.example` for the annotated list. In brief:

- `COMPANIES_HTTP_*` — user agent, timeout, and the **allow-list of hosts** the package may fetch from. A
  request (or a redirect) to any other host is refused before it leaves.
- `COMPANIES_STORAGE_*` — the disk and key prefix raw answers are kept under as evidence.
- `COMPANIES_DATAGOV_*` — the data.gov.ro CKAN base URL, how many datasets a discovery search scans, and
  the rows-per-upsert batch every bulk import writes.
- `COMPANIES_ONRC_*`, `COMPANIES_SIRUTA_*`, `COMPANIES_MFINANTE_*` — each a *discovery recipe*: the CKAN
  search that finds the dataset, the formats to read it from in order of preference (only streamable ones —
  never the legacy binary `.xls`), and the delimiter its text file uses. ONRC also has a second search,
  `COMPANIES_ONRC_NOMENCLATURE_QUERY`, for its companion decoder dataset. No URL or resource id is pinned;
  the publisher re-issues the file on every update, so the search resolves the current one at run time.
- `COMPANIES_ELICITATIE_*`, `COMPANIES_ANAF_*`, `COMPANIES_PORTAL_*` — the procurement API, the ANAF v9 VAT
  service, and the courts' portal.
- `COMPANIES_SEARCH_*` — the name-search result cap and how many recent contracts a profile shows.
- `COMPANIES_SCHEDULE_*` — whether the one daily task is registered, at what time, and which sources it
  advances.
- `COMPANIES_ENDPOINTS_*` — whether the read HTTP endpoints are registered, their URL prefix, and the
  middleware they run behind (pipe-separated).

## Sources and how they are pulled

**Bulk, from data.gov.ro, kept current by the one daily watcher.** Each import discovers its dataset's
current file through the CKAN API, downloads it (keeping the bytes as evidence), streams it in, and records
the run in the ledger. Each **skips itself when the published file has not changed** since its last success,
so a ~650 MB file is re-downloaded only when ONRC actually re-issues it.

Discovery resolves by the *file*, not by search rank: a query like `SIRUTA` matches many datasets, so the
import walks them newest-first and takes the first that actually carries the expected file — never a newer,
unrelated dataset that merely mentions the word. The financial statements, published one dataset per year,
are chosen by the latest *year* rather than the most recently edited dataset.

**Exactly which files are read, and from where.** ONRC spans two companion datasets, re-issued per
snapshot: the *"Firme…"* dataset holds the data, the *"Nomenclatoare…"* dataset holds the decoders — so
each has its own discovery query, and a decoder is never read from a stale bundle. Every file:

| File | Dataset | Delimiter | Into | Read by |
|---|---|---|---|---|
| `OD_FIRME` (~650 MB) | Firme | `^` | `ext_companies` (identity, address) | `companies:import-onrc` |
| `OD_STARE_FIRMA` (~90 MB) | Firme | `^` | `ext_companies.status` | `companies:import-onrc` |
| `N_STARE_FIRMA` | Nomenclatoare | `^` | decodes the state code → word | `companies:import-onrc` |
| `OD_CAEN_AUTORIZAT` (~440 MB) | Firme | `^` | `ext_company_caen` (authorised activities) | `companies:import-authorized-caen` |
| `N_CAEN` | Nomenclatoare | `^` | `ext_caen_codes` (nomenclature, both revisions) | `companies:import-caen` |
| `N_VERSIUNE_CAEN` | Nomenclatoare | `^` | decodes the CAEN edition → revision | `companies:import-caen` |
| `siruta_s…csv` | SIRUTA | `;` | `ext_siruta` (territory) | `companies:import-siruta` |
| `WEB_UU_AN{year}.txt` (~80 MB) | Situații financiare {year} | `,` | `ext_company_financials` (bilanț) | `companies:import-financials` |

Files in the Firme dataset we deliberately **don't** read: `OD_REPREZENTANTI_LEGALI`, `OD_REPREZENTANTI_IF`
(administrators and other natural persons — the GDPR line, no people in the record) and
`OD_SUCURSALE_ALTE_STATE_MEMBRE` (foreign branches, out of scope).

**The financial-statements dataset holds many files** — the Ministry splits each year by kind of entity:
`WEB_UU_AN{year}` is ordinary companies (SRL/SA, the one this package reads), `WEB_ONG` non-profits,
`WEBASIG` insurers, `WEB_IFN`/`WEB_INSTIT_DE_CREDIT` lenders, and so on. Each kind ships as a pair: a large
`.txt` (the data, headed `CUI,CAEN,I1…I20`) and a tiny `.csv` *dictionary* that says what each `I` column
is (`Cifra de afaceri neta;i13`). The import reads **both**: it maps our columns to the right `I` column
through the dictionary, by the Ministry's label — never a hard-coded position — because the `I` columns are
opaque and each segment's meaning is its own. The year comes from the dataset title, so a re-issue or
re-split does not move it off the right file.

**Importing history.** Each financial year is its own dataset, and the years accumulate (the write keys by
company *and* year), so a past year is backfilled by naming it:

```bash
php artisan companies:import-financials --year=2022    # omit --year for the latest
```

ONRC is different: its open dataset is a single *current snapshot* of the register ("…până la data de X"),
re-issued whole, not a per-period archive — so the package keeps the latest state rather than accumulating
ONRC history. Procurement, which *is* published as history, backfills by range (`--from/--to/--historic`).

```bash
php artisan companies:import-onrc            # company base record + standing (OD_FIRME, OD_STARE_FIRMA)
php artisan companies:import-onrc --only=firme
php artisan companies:import-caen            # CAEN nomenclature, both revisions (N_CAEN)
php artisan companies:import-authorized-caen # every authorised activity per company (~440 MB, ~15M rows)
php artisan companies:import-siruta          # territorial nomenclature (official SIRUTA file)
php artisan companies:import-financials      # latest year of accounts / bilanț (Ministry of Finance)
php artisan companies:import-procurement-reports           # a year of SEAP history (ADR open data), --year to backfill
php artisan companies:ingest-procurement --from=2024-01-01 --to=2024-01-31   # SEAP gap-fill via the live API
```

**Procurement comes from two channels.** The history is ADR's "Achiziții publice {year}" open data — the
quarterly SEAP reports, read for both the **direct acquisitions** (`raport-achizitii-directe`) and the
**tender contracts** (`raport-contracte`), each a streamed `.xlsx` carrying the CPV code, the authority, the
winning supplier (with CUI), the value and the dates. Only the streamable `.xlsx` quarters are read; ADR
sometimes publishes a quarter as legacy binary `.xls` (which cannot be streamed) — the **live e-licitație
JSON API** (`companies:ingest-procurement`) covers those and the current quarter the reports have not caught
up to. Both channels write the one `ext_company_procurement` table and dedupe on `(kind, external_id)`.

The watcher advances every enabled scheduled source:

```bash
php artisan companies:run                    # what cron calls
php artisan companies:run --only=onrc
```

A new bulk source becomes scheduled by implementing `Kern\Companies\Scheduling\ScheduledRunner` and being
tagged — the watcher picks it up with no change.

**On demand (pulled when a company page is seen, then cached):**

```bash
php artisan companies:refresh-tax 43314643          # ANAF VAT/activity standing (--force ignores the TTL)
php artisan companies:fetch-cases 43314643 --name="EXEMPLU SRL"   # court cases, non-personal facts only
```

A tax refresh also enriches the base record with ANAF's identity and **principal CAEN**, so an installation
that holds no bulk ONRC import still gains a company the day someone looks at it.

## Reading the record

Through the query classes:

```php
use Kern\Companies\Queries\CompanySearch;
use Kern\Companies\Queries\CompanyProfile;

$search  = app(CompanySearch::class);
$company = $search->byCui('RO43314643');            // exact, RO prefix tolerated
$matches = $search->byName('nordis', limit: 20);
$inCaen  = $search->byCaen('4110', 'rev2');          // by principal OR authorised activity
$mainOnly = $search->byCaen('4110', 'rev2', includeAuthorized: false);  // principal activity only

$profile = app(CompanyProfile::class)->forCui('43314643');
// $profile->company, ->taxStatus, ->financials, ->procurement, ->caseCount, ->recentContracts
```

Over HTTP (registered only when `COMPANIES_ENDPOINTS_ENABLED=true`, under the configured prefix/middleware):

```
GET {prefix}/companies/status            per-source ingestion state + record counts
GET {prefix}/companies/status/{source}   a source's recent run history
GET {prefix}/companies/{cui}             a company's profile
GET {prefix}/companies?q=…               search by name or CUI
GET {prefix}/companies?caen=4110&caen_revision=rev2   filter by activity
GET {prefix}/companies/procurement?cpv=39294100-0     procurement by CPV code (count, total, recent records)
```

From the command line:

```bash
php artisan companies:search 43314643
php artisan companies:search "nordis" --limit=10
```

## Reference files loaded by hand (fallback)

The CAEN revision correspondence (Rev.2 ↔ Rev.3) has no reliable free bulk source, so it is loaded from a
file an operator supplies; the SIRUTA and CAEN manual loaders remain as a fallback for an air-gapped load.

```bash
php artisan companies:load-caen-map  caen-correspondence.csv   # from_revision,from_code,to_revision,to_code[,note]
php artisan companies:load-siruta    siruta.csv                # package-shaped SIRUTA CSV
php artisan companies:load-caen      caen.csv                  # package-shaped CAEN CSV
```

A row whose column count does not match the header fails loudly, naming the line; a reload updates rows in
place (upsert on the natural key), it does not duplicate.

## Testing

The package runs standalone on SQLite in memory — no platform, no legislation, no Postgres:

```bash
composer install
vendor/bin/pest
```

Postgres-only SQL (the trigram indexes, the similarity ranking) is guarded by the driver, so the SQLite
lane is green and the Postgres-specific behaviour is covered by the embedded suite. The XLSX path needs
`ext-zip`; a test image without it cannot exercise that one reader.

## Notes

- ANAF's v9 field mapping is **confirmed against a live response** (CUI 43314643, 2026-12-01), isolated in
  `Sources\Anaf`. The data.gov.ro dataset structures (ONRC `OD_*`/`N_*` files, the Ministry of Finance
  `WEB_UU_AN` file and its `I1…I20` indicators) are likewise read from the live catalogue and kept in one
  parser each.
- **Financials — the current-year gap.** The Ministry's yearly file covers up to the last completed year;
  a per-CUI live lookup for a filing newer than that is a planned addition and awaits a verified endpoint.
- **CAEN filtering** matches both the *principal* activity (one per company, from ANAF, on `ext_companies`)
  and every *authorised* activity (`ext_company_caen`, from ONRC `OD_CAEN_AUTORIZAT`). The authorised set is
  the heavy one — ~440 MB, ~15 million rows — so it is its own source (`companies:import-authorized-caen`,
  and a scheduled runner): a real weight on the database, carried because the record is meant to be complete.
  ONRC's `VER_CAEN_AUTORIZAT` is the CAEN *edition* code from `N_VERSIUNE_CAEN` (verified against the data:
  "2" = Versiunea 2008 = Rev.2, "3" = Versiunea 2025 = Rev.3; "0"/"1" are the pre-Rev.2 1998/2003 editions).
  It is stored verbatim as `caen_version` — lossless — and a Rev.2/Rev.3 filter maps onto it, so
  `byCaen('6820', 'rev3')` narrows the authorised set to Rev.3 too.
- The Monitorul Oficial Partea IV feed is deferred — it is behind a JS-solved anti-bot challenge, and the
  free sources above cover the record without it.
