# kern/companies

The public record of a Romanian company, keyed by **CUI** (fiscal code): its identity and standing, the
public contracts it wins, its live VAT and activity status, and the count of its court cases — each fact
kept beside the official source it was read from. The data is global reference data: the same for everyone,
owned by no tenant, in `ext_` tables (the precedent is `kern/investments`, ADR 0025). A tenant's taxpayer
*links* to a company row by CUI; it does not own it.

The design is recorded in **ADR 0032** (`docs/adr/0032-companies-are-a-package-of-their-own.md`).

## What it keeps — and what it does not

| Table | What it holds | Source |
|---|---|---|
| `ext_companies` | one row per company: identity, legal form, status, CAEN, place (SIRUTA + names), address | ONRC / ANAF |
| `ext_company_tax_status` | live VAT / cash-VAT / split-VAT / inactivity / e-Invoice standing, one snapshot per CUI | ANAF v9 |
| `ext_company_procurement` | public contracts (direct acquisitions, tenders) the company took part in | SEAP / e-licitatie |
| `ext_company_procurement_stats` | the per-CUI procurement roll-up a profile reads instead of scanning the millions | derived |
| `ext_company_cases` | court cases — **non-personal facts only**: case number, court, subject, stage, party *count*, the company's own role | portal.just.ro |
| `ext_siruta` | the territorial nomenclature (county → locality → sector) with map coordinates | INS SIRUTA + GeoNames |
| `ext_caen_codes` | the activity nomenclature, Rev.2 and Rev.3 side by side | INS CAEN |
| `ext_caen_correspondence` | the Rev.2 ↔ Rev.3 mapping | INS |

**No people.** There is deliberately no table of administrators, shareholders or other natural persons.
That data has no free, lawful public source (only the paid ONRC RECOM feed), and it is the GDPR gate. The
courts' portal is read for the *count* of parties and the company's own procedural role; the parties'
names, which are natural persons, are read only to resolve that role and are then dropped — never stored.

## How it runs: embedded and standalone

The package depends on no concrete service. What it fetches with and what it writes raw answers to are two
contracts:

- `Kern\Companies\Contracts\HttpFetcher`
- `Kern\Companies\Contracts\ObjectStore`

Standalone, the service provider binds them to framework-native implementations: an allow-listed fetcher
over Laravel's HTTP client (`AllowlistedHttpFetcher`), and a disk-backed store over the filesystem
(`DiskObjectStore`). Embedded in TaxOS, the installation rebinds them to fetch through its own allow-listed
fetcher and store on its object storage (S3) — by pointing `COMPANIES_STORAGE_DISK` at the S3 disk, or by
rebinding the contract. **Nothing in the package names a binding**, so `kern/legislation` and `kern/platform`
are dev-only dependencies, never imported from `src/`.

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

2. `composer update kern/companies` — the provider `Kern\Companies\CompaniesServiceProvider` is
   auto-discovered.

3. Copy the variables from `.env.example` into the application's environment (TaxOS collects them with
   `php artisan kern:env`). **Every value is required and has no default in code**: a missing or malformed
   one fails at first use, naming the variable (ADR 0017).

4. `php artisan migrate` creates the `ext_*` tables. On Postgres the trigram indexes need
   `kern_unaccent` and `pg_trgm`, which `kern/legislation` installs; standalone, install them before
   migrating.

## Configuration

All configuration is environment-only; see `.env.example` for the annotated list. In brief:

- `COMPANIES_HTTP_*` — user agent, timeout, and the **allow-list of hosts** the package may fetch from. A
  request (or a redirect) to any other host is refused before it leaves.
- `COMPANIES_STORAGE_*` — the disk and key prefix raw answers are kept under as evidence.
- `COMPANIES_ELICITATIE_*` — the SEAP/e-licitatie API base URLs, page size and write-batch size.
- `COMPANIES_ANAF_*` — the v9 VAT web service URL, the batch size (≤100), and how long a tax-status
  snapshot is served before it is refetched.
- `COMPANIES_PORTAL_*` — the courts' portal SOAP endpoint and the cap on cases kept per search.
- `COMPANIES_SEARCH_*` — the name-search result cap and how many recent contracts a profile shows.
- `COMPANIES_SCHEDULE_*` — whether the one daily task is registered, at what time, and which sources it
  advances.
- `COMPANIES_REFERENCE_LOAD_CHUNK` — the upsert batch size when a nomenclature is loaded from a file.

## Sources and how they are pulled

**Scheduled (bulk, kept current by the watcher):**

- *SEAP / e-licitatie procurement* — the one daily task imports the day just past. Backfill a range by hand:

  ```bash
  php artisan companies:ingest-procurement --from=2024-01-01 --to=2024-01-31
  php artisan companies:ingest-procurement --from=2010-01-01 --to=2010-12-31 --historic
  ```

The watcher itself:

```bash
php artisan companies:run                 # advance every enabled scheduled source (what cron calls)
php artisan companies:run --only=elicitatie
```

A new bulk source becomes scheduled by implementing `Kern\Companies\Scheduling\ScheduledRunner` and being
tagged — the watcher picks it up with no change.

**On demand (pulled when a company page is seen, then cached):**

```bash
php artisan companies:refresh-tax 24749102          # ANAF VAT/activity standing (--force ignores the TTL)
php artisan companies:fetch-cases 24749102 --name="EXEMPLU SRL"   # court cases, non-personal facts only
```

In code, resolve the services from the container:

```php
app(Kern\Companies\Sources\Anaf\RefreshTaxStatus::class)->refreshIfStale($cui);
app(Kern\Companies\Sources\Portal\FetchCompanyCases::class)->fetch($cui, $name);
```

**Reference nomenclatures (loaded occasionally from a file):**

```bash
php artisan companies:load-siruta    siruta.csv
php artisan companies:load-caen      caen-rev3.csv
php artisan companies:load-caen-map  caen-correspondence.csv
```

## Reading the record

```php
use Kern\Companies\Queries\CompanySearch;
use Kern\Companies\Queries\CompanyProfile;

$search  = app(CompanySearch::class);
$company = $search->byCui('RO24749102');       // exact, RO prefix tolerated
$matches = $search->byName('exemplu', limit: 20);

$profile = app(CompanyProfile::class)->forCui('24749102');
// $profile->company, ->taxStatus, ->procurement, ->caseCount, ->recentContracts
```

From the command line:

```bash
php artisan companies:search 24749102
php artisan companies:search "exemplu" --limit=10
```

## Reference CSV formats

Each loader reads a CSV with a header row; column names are case-insensitive. The operator produces these
from the official sources (the package owns the shape, not the fetch).

- **SIRUTA** (`companies:load-siruta`): required `siruta_code,name,kind`; optional
  `parent_code,county_code,county_name,county_plate,region,latitude,longitude`. `kind` is one of
  `county, municipality, town, commune, village, sector`. Coordinates come from GeoNames, merged in during
  ETL, at locality level.
- **CAEN** (`companies:load-caen`): required `revision,code,kind,label`; optional `parent_code`.
  `revision` is `rev2` or `rev3`. The same shape loads either revision.
- **CAEN correspondence** (`companies:load-caen-map`): required
  `from_revision,from_code,to_revision,to_code`; optional `note` (`exact`, `split` or `merge`).

A row whose column count does not match the header fails loudly, naming the line; a reload updates rows in
place (upsert on the natural key), it does not duplicate.

## Testing

The package runs standalone on SQLite in memory — no platform, no legislation, no Postgres:

```bash
composer install
vendor/bin/pest
```

Postgres-only SQL (the trigram indexes, the similarity ranking) is guarded by the driver, so the SQLite
lane is green and the Postgres-specific behaviour is covered by the embedded suite.

## Notes

- ANAF's v9 response shape could not be reached from the build environment; its field mapping is isolated
  in `Sources\Anaf\TaxStatus` and should be reconfirmed against a live answer when first wired.
- The Monitorul Oficial Partea IV feed is deferred — it is behind a JS-solved anti-bot challenge, and the
  free sources above cover the record without it.
