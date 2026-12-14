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
| `ext_companies` | one row per company: identity, legal form, standing, principal CAEN, place (county and locality names, as ONRC writes them), address | ONRC open data / ANAF |
| `ext_company_former_registrations` | the registrations a CUI held before the one it lives under — SENSIBLU SRL (București, radiată) before DR.MAX S.R.L. (Ilfov) | ONRC `OD_FIRME` |
| `ext_company_state_codes` | every ONRC state a company holds — several at once (in operation *and* office lease expired) | ONRC `OD_STARE_FIRMA` |
| `ext_company_states` | ONRC's ~180 state codes: phrase, the standing it reduces to, state (1xxx) or mention (2xxx) | ONRC `N_STARE_FIRMA` |
| `ext_company_tax_status` | live VAT / cash-VAT / split-VAT / inactivity / e-Invoice standing, one snapshot per CUI | ANAF v9 |
| `ext_company_financials` | yearly accounts (bilanț): turnover, result, assets, liabilities, equity, employees | Ministry of Finance |
| `ext_payers` | every legal person registered as a taxpayer — companies *and* public institutions — with its place (county and locality names) | Ministry of Finance taxpayer register |
| `ext_place_names` | each (county, locality) spelling the registers write, once, with its SIRUTA codes — what a company, former registration, payer and SEAP party point at (`place_name_id`) | built by the imports, matched against `ext_siruta` |
| `ext_seap_procedures` | what an authority put out to tender: one row per initiation notice — title, type, status, CPV, estimated value, currency | SEAP open data (ADR) |
| `ext_seap_procedure_lots` | the lots a procedure is divided into: number, name, estimated value | SEAP open data (ADR) |
| `ext_seap_contracts` | what was signed: one row per contract, its value counted once — date, value, legislation, criteria, framework agreement | SEAP open data (ADR) |
| `ext_seap_contract_lots` | the lots a contract was signed for, each linked to its procedure's lot; a lot's own value only when each lot had one | SEAP open data (ADR) |
| `ext_seap_contract_winners` | who signed each contract — a row per winner, so a contract won jointly lists every company | SEAP open data (ADR) |
| `ext_seap_contract_changes` | amendments to contracts: what changed, the value before and after **in the change's own currency** (`currency_id`: RON, EUR or USD; hundredths, hence `_minor`) | SEAP open data (ADR) |
| `ext_seap_direct_acquisitions` | direct purchases (`DA…`, online, from the SEAP catalogue) and direct-award notifications (`DAN…`, bought offline and reported after): authority, supplier, object, CPV, value — and the value check's result, `superseded_by_id` / `value_suspect` | SEAP open data (ADR) |
| `ext_seap_parties` | every authority and winner, once — a Romanian one by CUI, a foreign one by its own code, else by name | SEAP open data (ADR) |
| `ext_seap_terms`, `ext_seap_cpv_codes` | the reports' short lists (procedure type, legislation, currency, …) and the CPV codes with their labels, once each | SEAP open data (ADR) |
| `ext_company_procurement_stats` | the per-CUI procurement roll-up a profile reads instead of scanning the millions | derived |
| `ext_company_cases` | court cases — **non-personal facts only**: case number, court, subject, stage, party *count*, the company's own role | portal.just.ro |
| `ext_siruta` | the territorial nomenclature (county → commune/town/municipality → village/locality, Bucharest's sectors), with coordinates | INS SIRUTA (data.gov.ro) + GeoNames |
| `ext_company_caen` | every activity a company is *authorised* for (the many side; principal is on `ext_companies`) | ONRC `OD_CAEN_AUTORIZAT` |
| `ext_caen_codes` | the activity nomenclature, Rev.2 and Rev.3 side by side | ONRC `N_CAEN` |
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

4. `COMPANIES_ENABLED=true`, then `php artisan migrate` creates the `ext_*` and `companies_*` tables. Off
   (`false`), the package loads no migration, registers no import command, schedules nothing and declares no
   permission — only `companies:purge` stays. On Postgres the trigram indexes need `kern_unaccent` and
   `pg_trgm`, which `kern/legislation` installs; standalone, install them before migrating.

   In Kern the register is a workspace (ADR 0034): it is on when `KERN_WORKSPACES` lists `companies`, and
   `COMPANIES_ENABLED` is not read. The switch is a make target, never the web application:

   ```bash
   make workspace-on NAME=companies     # the migrations as the database owner, workers restarted, permissions added
   make workspace-off NAME=companies    # nothing is deleted; workspace-on brings it back as it was
   make workspace-purge NAME=companies  # once off: every table, row and evidence file, after "delete companies" is typed
   ```

   Each refuses while a task is running (`kern:operations:running`).

## Configuration

All configuration is environment-only; see `.env.example` for the annotated list. In brief:

- `COMPANIES_ENABLED` — the module switch, `true` or `false`, for an application that installs the package on
  its own (Kern sets it from `KERN_WORKSPACES`). Read at boot and strict there: any other value stops the boot by
  name.
- `COMPANIES_API_FAILED_KEYS_PER_MINUTE` — requests a minute one address may make with an invalid API key
  before it is answered 429. A plan's own limits are edited in the admin.
- `COMPANIES_HTTP_*` — user agent, timeout, and the **allow-list of hosts** the package may fetch from. A
  request (or a redirect) to any other host is refused before it leaves.
- `COMPANIES_STORAGE_*` — the disk and key prefix the published files are kept under as evidence, and how
  many copies of one file are kept (`KEEP_COPIES`; older ones are deleted as a new one is stored) (the
  bulk registers, GeoNames). The two live lookups keep no raw answer: the courts' portal names every party
  to a case, private persons among them, and ANAF's answer carries addresses, telephones and, for a sole
  trader, a person's name — only the facts read from them are stored.
  Both must name a place of the module's own (no `.` or `..`, an absolute download folder at least two
  folders deep): `companies:purge` empties them.
- `COMPANIES_DATAGOV_*` — the data.gov.ro CKAN base URL, how many datasets a discovery search scans, and
  the rows-per-upsert batch every bulk import writes.
- `COMPANIES_ONRC_*`, `COMPANIES_SIRUTA_*`, `COMPANIES_MFINANTE_*` — each a *discovery recipe*: the CKAN
  search that finds the dataset, the formats to read it from in order of preference (only streamable ones —
  never the legacy binary `.xls`), and the delimiter its text file uses. ONRC also has a second search,
  `COMPANIES_ONRC_NOMENCLATURE_QUERY`, for its companion decoder dataset, and the Ministry of Finance has
  `COMPANIES_MFINANTE_FILES`, the kinds of filer to read. No URL or resource id is pinned;
  the publisher re-issues the file on every update, so the search resolves the current one at run time.
- `COMPANIES_ANAF_*`, `COMPANIES_PORTAL_*` — the ANAF v9 VAT
  service (CUIs per request, how long a snapshot is current, companies per background round, and the least
  time between two requests, held across every process), and the courts' portal — with
  `COMPANIES_PORTAL_REFRESH_HOURS`, how long a company's cases stand before a visitor may ask the portal again,
  and `COMPANIES_PORTAL_LOOKUPS_PER_MINUTE`, how many lookups visitors may set off a minute across the installation.
- `COMPANIES_PROCUREMENT_SUSPECT_ABOVE_LEI`, `COMPANIES_PROCUREMENT_CORRECTION_DAYS` — the direct-acquisition
  value check (below): the value above which one is looked at, and how many days a correcting notice may follow.
- `COMPANIES_SEARCH_*` — the name-search result cap and how many recent contracts a profile shows.
- `COMPANIES_SCHEDULE_*` — whether the one daily task is registered, at what time, and which sources it
  advances.
- `COMPANIES_SEARCH_*` also sets the shortest name search accepted (`MIN_TERM_LENGTH`).

## Sources and how they are pulled

**Bulk, from data.gov.ro, kept current by the one daily watcher.** Each import discovers its dataset's
current file through the CKAN API, downloads it (keeping the bytes as evidence), streams it in, and records
the run in the ledger. Each **skips itself when the published file has not changed** since its last success,
so a ~650 MB file is re-downloaded only when ONRC actually re-issues it.

Discovery resolves by the *publisher* and the *file*, not by search rank: a query like `SIRUTA` matches many
datasets — APIA's farm parcels among them — so the import considers only the datasets of the source's own
publishers (`COMPANIES_{SOURCE}_PUBLISHERS`, the catalogue organization's `name`: `onrc`,
`institutul-national-de-statistica`, `mfp`, `agentia-pentru-agenda-digitala-a-romaniei`), walks those
newest-first, and takes the first that actually carries the expected file — never another institution's
dataset, however new, nor one that merely mentions the word. The financial statements, published one dataset per year,
are chosen by the latest *year* rather than the most recently edited dataset.

**Exactly which files are read, and from where.** ONRC spans two companion datasets, re-issued per
snapshot: the *"Firme…"* dataset holds the data, the *"Nomenclatoare…"* dataset holds the decoders — so
each has its own discovery query, and a decoder is never read from a stale bundle. Every file:

| File | Dataset | Delimiter | Into | Read by |
|---|---|---|---|---|
| `OD_FIRME` (~650 MB) | Firme | `^` | `ext_companies` (identity, address), `ext_company_former_registrations` | `companies:import-onrc` |
| `OD_STARE_FIRMA` (~90 MB) | Firme | `^` | `ext_company_state_codes`, and `ext_companies.status` from them | `companies:import-onrc` |
| `N_STARE_FIRMA` | Nomenclatoare | `^` | `ext_company_states` (code → phrase, standing, state or mention) | `companies:import-onrc` |
| `OD_CAEN_AUTORIZAT` (~440 MB) | Firme | `^` | `ext_company_caen` (authorised activities) | `companies:import-onrc-activities` |
| `N_CAEN` | Nomenclatoare | `^` | `ext_caen_codes` (nomenclature, both revisions) | `companies:import-references` |
| `N_VERSIUNE_CAEN` | Nomenclatoare | `^` | decodes the CAEN edition → revision | `companies:import-references` |
| `siruta_s…csv` | SIRUTA | `;` | `ext_siruta` (territory) | `companies:import-references` |
| `RO.zip` → `RO.txt` | GeoNames (not data.gov.ro) | tab | coordinates on `ext_siruta` | `companies:import-references`, after SIRUTA |
| `WEB_UU_AN{year}.txt` (~80 MB) | Situații financiare {year} | `,` | `ext_company_financials` (bilanț, micro and small) | `companies:import-financials` |
| `WEB_BL_BS_SL_AN{year}.txt` (~9 MB) | Situații financiare {year} | `,` | `ext_company_financials` (large and medium) | `companies:import-financials` |
| `WEB_IR_AN{year}.txt` | Situații financiare {year} | `,` | `ext_company_financials` (IFRS filers) | `companies:import-financials` |

**One CUI, several registrations.** `OD_FIRME` lists a CUI once per registration number it ever held: a company
that moves county is struck out of the old county's register and entered in the new one, under the same CUI
(95 158 CUIs in the 2026 file). The company keeps the registration it lives under — one not radiată, then the
most recently entered, then the last listed — so its name, address, standing and authorised activities are the
live ones; every other registration is kept in `ext_company_former_registrations` and answered on the profile as
`former_registrations` (name, number, place, when it was entered, its standing). ONRC gives no date a
registration ended, only when each began.

**SIRUTA's `TIP`** is decoded by INS's code list: 40 county · 1/4 municipality · 2/5 town · 3 commune ·
6 Bucharest sector · 9/10/17/18 a municipality's or town's component locality (the city itself among them) ·
11/19/22/23 village. A code outside the list fails the import by name rather than being filed under a guess.

**GeoNames** places SIRUTA on a map, in the same run, after SIRUTA has loaded (and again only after a new
SIRUTA edition). GeoNames files each Romanian populated place under the **SIRUTA code of its commune or
town**, so nothing is matched across the country by name: a commune/town/municipality (and Bucharest) takes
the GeoNames unit carrying its own code; a village or locality is matched by name among its own commune's or
town's places, accents aside; a sector is "Sector N" of the city; a county comes through the units under it.
On the 2026 files this locates 16,908 of 16,978 places; the rest keep no coordinates (never a guess) and the
run says how many. GeoNames data is [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/): an
installation that shows the coordinates credits GeoNames (geonames.org).

Files in the Firme dataset we deliberately **don't** read: `OD_REPREZENTANTI_LEGALI`, `OD_REPREZENTANTI_IF`
(administrators and other natural persons — the GDPR line, no people in the record) and
`OD_SUCURSALE_ALTE_STATE_MEMBRE` (foreign branches, out of scope).

**The financial-statements dataset holds many files** — the Ministry splits each year by kind of filer:
`WEB_UU_AN{year}` micro and small companies, `WEB_BL_BS_SL_AN{year}` large and medium ones (the full balance
sheet), `WEB_IR_AN{year}` those reporting under IFRS, `WEB_ONG` non-profits, `WEBASIG` insurers,
`WEB_IFN`/`WEB_INSTIT_DE_CREDIT` lenders, and so on. A company files as one kind in a year — one that grows
moves from the small file to the large one (6,822 did between 2024 and 2025). Which kinds are read is
`COMPANIES_MFINANTE_FILES`: by default the three company kinds (2025: 844,207 + 74,025 + 102 filers);
non-profits and the financial sector are left out.

**A file is taken by the year its own name carries, never by the dataset's title.** The names drift —
`web_uu_an2024.txt` was `webuuan2018.txt`, and the micro dictionary was `webuu2015.csv` — so names are matched
underscores aside. And a title is not always what the dataset holds: "Situații financiare 2020" is an archive of
the 2011–2020 files, and "…2021" carries 2012–2021. A year published twice (2024 and its "actualizat iunie
2026") is read from the more recently updated dataset. Every year from 2014 on is published this way.

Each kind ships as a pair: a large `.txt` (the data, headed `CUI,CAEN,I1…I20`) and a tiny `.csv`
*dictionary* that says what each `I` column is (`Cifra de afaceri neta;i13`). The import reads **both**: it
maps our columns to the right `I` column through the dictionary, by the Ministry's label — never a
hard-coded position — because the `I` columns are opaque and each kind's meaning is its own. The labels
differ between kinds (`Profit brut` for small companies, `Profitul brut` for large), and so do the names —
the IFRS dictionary is `web_ir_{year}.csv`, without the `_an` — so each kind is configured as a
`data:dictionary` pair. Each file is its own run, with its own evidence and its own unchanged-skip. The year
comes from the dataset title (the dataset that carries the first configured kind), so a re-issue or
re-split does not move it off the right file.

**Importing history.** Each financial year is its own dataset, and the years accumulate (the write keys by
company *and* year), so a past year is backfilled by naming it:

```bash
php artisan companies:import-financials --year=2022    # one year; omit for the latest
php artisan companies:import-financials --from=2018    # every year from 2018 to the latest, oldest first
```

**The taxpayer register** ("Date de identificare plătitori", the Ministry of Finance, yearly) is a second
Ministry dataset, imported apart from the accounts, with the reference data (`companies:import-references`): it
is a snapshot of who is registered and where, not a year's figures, and one failing must not hold up the other. It lists the public
institutions too — town halls, schools, hospitals, which no trade register holds — and so is what places a
procurement authority: 99% of SEAP's authorities are in it. Only legal persons (`TIP_CONTRIB` PJ) are kept;
the natural persons it also lists are passed over as they are read.

An edition comes in parts by fiscal-code range (`…_a`, `…_b`), each published as `.csv` and `.txt` — the same
bytes — and later re-issued as `…_actualizat_iulie.txt`; each part is read once, from its newest file. Some
editions are UTF-8, older ones the Windows Romanian code page (CP1250); each value is read as UTF-8 either way.
The parts are read together, each its own run, and a payer no part listed is then removed — unless that would
be more than `COMPANIES_DATAGOV_SNAPSHOT_MAX_REMOVED_PERCENT` of the register, which fails the run with
nothing removed. The register gives a Bucharest sector in a column of its own; it is folded into the locality
("BUCURESTI Sectorul 2"), as ONRC writes it.

**Places → SIRUTA codes.** A place is kept once per *spelling*, as the register wrote it, in `ext_place_names`
(some 60 000 rows for 4 million companies and 1.8 million payers), with its SIRUTA codes. A company, a former
registration, a payer and a SEAP party point at it by `place_name_id`, never repeating the names:

```sql
select c.name, p.county_name, p.locality_name, p.county_siruta_code, p.locality_siruta_code
from ext_companies c
join ext_place_names p on p.id = c.place_name_id
```

An import hands each batch to `PlaceNames::pointAtPlaces()` before writing it: a spelling not held yet is
added, matched, and every row gets its id — two reads and at most one write a batch. The SIRUTA import
re-matches every spelling (a place renamed or regrouped) and drops those nothing points at; it never rewrites
the big tables, so it takes seconds. A spelling with no match keeps `null` codes, never a made-up one: a foreign
address ONRC files under the county "1.Eroare", or ONRC's own "***localitatea negasita***".

How a spelling is matched (`SirutaPlaces`), to the county and to the unit (municipality, town, commune,
Bucharest sector) the locality is in — a village names its commune:

| Rule | Register writes | Matches |
|---|---|---|
| diacritics (ş or ș), case and punctuation set aside | `BUCURESTI Sectorul 2` | Bucureşti Sectorul 2 |
| prefix words dropped, written out or abbreviated | `Județul Vâlcea`, `Com. Soveja`, `Mun. Bucureşti` | Vâlcea, Soveja, Bucureşti |
| the unit after a comma or a spaced dash | `Sat Dudu, Comuna Chiajna`, `Sat Dragosloveni - Com. Soveja` | Chiajna, Soveja |
| the old "î" inside a word read as "â" | `Sîngeorgiu` | Sângeorgiu |
| abbreviated first word | `TG-JIU`, `M.CIUC`, `TR.MAGURELE`, `OD.SECUIESC`, `RM. VALCEA`, `SF. GHEORGHE`, `DR.TR.SEVERIN`, `C-LUNG` | Târgu Jiu, Miercurea Ciuc, Turnu Măgurele, Odorheiu Secuiesc, Râmnicu Vâlcea, Sfântu Gheorghe, Drobeta-Turnu Severin, Câmpulung |
| a Bucharest sector written any way, nothing else beside it | `1 Sectorul 1`, `Sector 6 - Mun. Bucureşti Sectorul 6` | Bucureşti Sectorul 1, 6 (`PARIS Sectorul 1` matches none) |
| **only when nothing else matched:** a, ă, â, î and i read as one letter | `TIRGU MURES`, `Râşca` (SIRUTA writes `RIŞCA`), `Bîra` (`BIRA`) | Târgu Mureş, Rişca, Bira |

The last rule exists because the pre-1993 spelling written without diacritics ("Tirgu") and the modern one
("Targu") differ in a letter no rule turns into the other, and SIRUTA has itself lost the î in some names. A
name is taken only when exactly one unit in the county answers it; a village name two communes share (Ungureni,
Satu Nou — the payers register gives the village alone) resolves to no unit rather than a guess. On the 2026
editions this places all but 0.07% of companies and 2.3% of payers — the payers' rest are foreign addresses and
those shared village names.

A SEAP party has no address, so it is placed by its CUI: `ext_seap_parties.place_name_id` points at the
place the taxpayer register gives it (it holds town halls, schools and hospitals), else the ONRC's. The
SEAP import and every place re-match refresh the pointer, writing only the parties that moved (about 9 s
for the 110 000 parties the first time, 3 s after). A party neither register holds stays unplaced.

ONRC is different: its open dataset is a single *current snapshot* of the register ("…până la data de X"),
re-issued whole, not a per-period archive — so the package keeps the latest state rather than accumulating
ONRC history. Procurement, which *is* published as history, backfills a year at a time (`--year`).

**How ONRC is written — only what changed.** Both ONRC files are re-issued whole, but between two editions
almost nothing in them changes, so neither import rewrites the register:

- **States** first (`OD_STARE_FIRMA`, 4.7M rows): applied as a snapshot of (registration number, code)
  pairs — the pairs the file gained are added, the ones it lost removed, nothing else written. 375 283
  companies hold several codes at once: ONRC's *states* (1xxx — `funcțiune`, `radiată`, `faliment`) and the
  *mentions* beside them (2xxx — `sediu expirat`, an unfiled balance sheet). A company's `status` is the most
  severe of its states (radiated › insolvent › dissolving › suspended › active), rewritten only where it
  changes. The mentions never set it: "sediu radiat" is the office struck out, not the company.
- **Firms** next (`OD_FIRME`, 4.2M rows): streamed into a temporary table, then new companies are inserted
  (taking their standing from the states as they are), changed ones rewritten, and those the file no longer
  lists marked `missing_since` (cleared if they return). The rest are compared and left alone.
- **A broken file is refused**, not applied: one that would remove more than
  `COMPANIES_DATAGOV_SNAPSHOT_MAX_REMOVED_PERCENT` of the states, or leave that share of the companies
  unlisted, fails with nothing changed. A broken file and a real mass change look the same, so a person
  decides: after checking the edition, re-run with `--max-removed-percent=N` (the task's own field) for that
  run only.

Measured on the 2026 files (Postgres with 4 GB): states ~20 s on a fresh load and ~10 s for a new edition;
firms ~5 min on a fresh load and ~1.5 min for a new edition (most of it reading the 697 MB file). Give
Postgres memory to match: the companies table and its indexes are ~3 GB, and with 128 MB of cache the same
writes wait on disk — the dev stack runs it with 4 GB (`compose.services/postgres.dev.yaml`,
`shared_buffers` 1 GB).

**The reference data comes first.** SIRUTA (with its GeoNames coordinates), the CAEN nomenclature and the
taxpayer register are what every other import resolves against — a place to its SIRUTA code, an activity code to
its edition, an authority to its town. One command loads them together, in that order; each keeps its own run,
file and evidence, and skips a file it has already read. Until each of SIRUTA, CAEN and the taxpayer register has
loaded once, every other import (ONRC, authorised CAEN, the accounts, SEAP, ANAF's background refresh) refuses
to start, recorded as a failed run that says so (`ReferenceData`).

```bash
php artisan companies:import-references      # SIRUTA + GeoNames, CAEN (N_CAEN), the taxpayer register — run first
php artisan companies:import-onrc            # the states, then the company base record (OD_STARE_FIRMA, OD_FIRME)
php artisan companies:import-onrc-activities # the authorised activities (OD_CAEN_AUTORIZAT), after the firms: a task of its own
php artisan companies:import-onrc --only=firme   # or status, or caen
php artisan companies:import-onrc --max-removed-percent=40   # this run only, after checking a large change is real
php artisan companies:import-onrc --only=firme --force       # read the firm register again though unchanged (after clearing the companies)
php artisan companies:import-financials      # latest year of accounts / bilanț (Ministry of Finance); --from=2018 for every year since
php artisan companies:import-procurement-reports           # the latest year of SEAP procurement (ADR open data), then the totals and rankings
php artisan companies:import-procurement-reports --year=2025   # …or a past year, to backfill
php artisan companies:import-procurement-reports --force       # read every file again, changed or not
```

**Procurement is ADR's "Achiziții publice {year}" open data** — the quarterly SEAP reports, six of each
quarter's kinds read (the dynamic-purchasing invitations, a hundred rows with no winner, are not):

| Report | Becomes |
|---|---|
| Anunturi de initiere | a procedure (authority, title, type, status, award mode, JOUE, CPV, estimated value, currency) and a lot per row |
| Contracte | a contract per award notice, number, date and set of winners, with its lots and a winner row per company that won it |
| Anunturi de atribuire … fara anunt de initiere | a contract awarded without a call, with its own title |
| Date din modificare contract | a contract change: description, value before and after, currency |
| Achizitii directe / Notificari de atribuire la cumpararea directa | a direct acquisition: authority, supplier, object, CPV, programme, value |

**Normalised, not flattened.** A text that repeats — an authority, a winner, a CPV label, a procedure type, a
currency — is stored once (`ext_seap_parties`, `ext_seap_cpv_codes`, `ext_seap_terms`) and pointed at by id.
A party with a Romanian CUI meets the companies register by that CUI, by value: the SEAP tables are whole
without the register, and either can be loaded first. A foreign winner keeps its own code as written
(`NL 817417813B01`) and never becomes a Romanian CUI. A contract names its procedure's notice and is linked to
the procedure once that is loaded, whichever year's file brings it, and each of its lots to the procedure's lot
of that number — whose name is the contract's title when it was signed for that one lot and the report gives it
none. Each fact names the run it was read in,
whose row names the file and its evidence.

**A contract once, with its lots.** The contracts report gives a line per lot and winner, and a contract
signed for several lots carries its whole value on each of its lines: Romsilva's contract 1663 (CAN1173907), for
lots 27, 28 and 29, is 256 150 lei on all three — the three lots' estimates add up to 259 934. Read a row per
lot, it counted three times; across 2025–2026, 55 600 contracts summed to 7 190 bn lei for 256 bn signed. So a
contracts file is staged whole and put back together a slice of award notices at a time: a **lot** is the lines
of one notice, number, date and lot; a **contract** is the lots of one notice, number, date and set of winners —
an authority reuses a number the same day for contracts with different suppliers (CAN1124546's 10991.1 is Tunic
Prod's, for 34 lots, and Transcom Videle's, for two). Its value is the one its lots repeat, or their sum when each
lot has its own (A 8280: 580 + 1 416 + 360 lei), and only then does a lot keep a value. Every count and sum —
summaries, rankings, the per-company roll-up — reads a contract once. A notice a file is read again for is
rewritten whole: a contract the file no longer lists goes, the others keep their ids.

**How a file is read.** A file's kind comes from the publisher's title for it as well as its name — ADR names
some files generically (`achizitii.xlsx`) but titles every one ("Achizitii directe TIII 2026") — and its header
has the last word: each kind has a column no other carries, so a file titled as one kind but holding another
(T2 2025's "fara anunt de initiere" is the direct-award notifications) is read as what it holds, and its run says
so. A header that is no kind's is refused by name; that file's run fails, the year's other files are still
read, and the import fails at the end. Only the streamable `.xlsx`/`.ods` quarters are
read; a file's format is taken from its extension, since the catalogue's hand-typed label is often wrong, and a
quarter published as legacy binary `.xls` is skipped. A year's files load procedures first. Each file is its own
run, skipped when unchanged; rows are written a batch at a time — the batch's new parties, terms and CPV codes
in one statement each, then the facts in one statement per table. Afterwards contracts are linked to their
procedures in one join, direct acquisitions' values are checked, and the per-company roll-up is rebuilt in one
grouped statement: a contract won jointly counts in full for each winner, and the CPV view counts it once.

**Money.** Every value is a whole number of hundredths — bani for lei — never a float: 0.1 + 0.2 is not 0.3 in
floating point, and summed over millions of rows the error shows; PHP has no decimal type and SQLite no exact
one, while a `bigint` adds exactly on both. Values are read from the reports' "(RON)" columns, whatever currency
the procedure ran in. A contract change's columns carry no "(RON)": they are in the change's own `Moneda`, kept
as `value_before_minor` / `value_after_minor` beside `currency_id` and answered with the currency's code.

**A direct acquisition's value is checked.** An offline notification's value is typed by hand, and SEAP keeps
the typo: ADP Oradea's 2.3 t of pork, `DAN2731305`, is 62 427 401 511,30 lei in the report — 62 427,40 lei with
the CPV's first digits run on. When an authority notices, it publishes the notice again, correct
(`DAN2734431`, four days later); the wrong one stays. After every import each value over `COMPANIES_PROCUREMENT_SUSPECT_ABOVE_LEI` is matched
against the notices that could correct it — same authority, same supplier, published within
`COMPANIES_PROCUREMENT_CORRECTION_DAYS` after, and a value whose digits (trailing zeros aside, at least three)
are how the wrong value starts (`6242740` bani → `6242740151130`). Exactly one match: the wrong record points at
it (`superseded_by_id`) and leaves every list, total, ranking and roll-up — opened by its id, it names its
correction. None, or more than one: it is `value_suspect` — listed and counted, but its value is never summed.
The marks are recomputed whole on each run, so a correction that comes in a later file turns a suspect into a
replaced one. Nothing is guessed: no value is ever rewritten, only pointed at the notice that states it.

The watcher advances every enabled scheduled source, the reference data (SIRUTA, CAEN, the taxpayer register) first:

```bash
php artisan companies:run                    # what cron calls
php artisan companies:run --only=onrc
```

A new bulk source becomes scheduled by implementing `Kern\Companies\Scheduling\ScheduledRunner` and being
tagged — the watcher picks it up with no change.

**One company, on demand:**

```bash
php artisan companies:refresh-tax 12345674          # ANAF VAT/activity standing (--force ignores the TTL)
php artisan companies:fetch-cases 12345674 --name="EXEMPLU SRL"   # court cases, non-personal facts only
```

Nothing is fetched by reading a profile: the read endpoints serve what is stored. An installation decides
when to call these (TaxOS: from its own screens).

**ANAF standing, in the background:**

```bash
php artisan companies:refresh-tax-statuses   # one round: the companies whose snapshot is missing or past its life
```

Run it often (TaxOS: every five minutes, as a task). Each round takes up to `COMPANIES_ANAF_REFRESH_PER_RUN`
due companies — never checked first, then the longest-unchecked; dissolved (radiated) ones are skipped — and
asks ANAF about them `COMPANIES_ANAF_BATCH_SIZE` at a time, `COMPANIES_ANAF_REQUEST_INTERVAL_SECONDS` apart.
A CUI ANAF does not know is remembered as checked, so it waits its turn like any other. The first request that
fails ends the round; what was answered before it is kept, and the next round picks up what is still due.

A tax refresh also enriches the base record with ANAF's identity and **principal CAEN**, so an installation
that holds no bulk ONRC import still gains a company the day it is checked — with its registered office when
it is a legal person (`forma_organizare`), never a sole trader's (usually their home), and never a telephone.
An existing company keeps its name, standing and address from ONRC; only the CAEN is refreshed. ANAF's
registration state (`RADIERE din data …`) and ONRC's state names are read by one shared matcher
(`CompanyStatus::fromRegisterWord`), so both sources agree. The tax snapshot also keeps the date the company
joined RO e-Factura (`efactura_since`).

**Procurement details from e-licitatie, on opening and in the background:**

```bash
php artisan companies:fetch-procurement-details              # one round: the records due
php artisan companies:fetch-procurement-details DA41116398   # one record, now
```

The open-data reports leave out what only SEAP's own site shows: a direct acquisition's articles (quantity, unit,
prices), terms and state; a notification's document and contract date; a notice's lots, awarded or cancelled and
why. Each record is found by its number in its kind's list (`DA…`, `DAN…`, `CAN…`), then read by e-licitatie's id,
and kept in tables of its own (`ext_seap_*_details`, `…_items`, `…_lots`) that a report import never touches. Opening a
record (`GET procurement/{kind}/{id}`) reads it when due — a direct acquisition or notification there and then, a
notice queued (`live.pending`) — and the round reads the rest. A record is due when never read; again after
`COMPANIES_ELICITATIE_REFRESH_HOURS` while its state can change, never once final; a number e-licitatie does not
know, after each of `COMPANIES_ELICITATIE_NOT_FOUND_RETRY_DAYS`, then never. A 429, server error or timeout only
puts the record off (after `COMPANIES_ELICITATIE_MAX_FAILURES` in a row, for good: some notices with hundreds
of lots take e-licitatie longer than a request may); a 403 or an answer not understood stops every read for `COMPANIES_ELICITATIE_PAUSE_MINUTES`.
No person's name, e-mail, telephone or platform account is ever read out of an answer.

## Reading the record

Through the query classes:

```php
use Kern\Companies\Queries\CompanySearch;
use Kern\Companies\Queries\CompanyProfile;
use Kern\Companies\Queries\ProcurementFilter;
use Kern\Companies\Queries\ProcurementRecords;

$search  = app(CompanySearch::class);
$company = $search->byCui('RO12345674');            // exact, RO prefix tolerated
$matches = $search->byName('exemplu', limit: 20);
$inCaen  = $search->byCaen('4110', 'rev2');          // by principal OR authorised activity
$mainOnly = $search->byCaen('4110', 'rev2', includeAuthorized: false);  // principal activity only

$profile = app(CompanyProfile::class)->forCui('12345674');
// $profile->company, ->taxStatus, ->financialYears, ->procurement, ->caseCount, ->recentProcurement

$records = app(ProcurementRecords::class);
$filter  = new ProcurementFilter(supplier: '9010105', from: '2025-01-01');
$records->page($filter, page: 1, perPage: 20);   // ->total, ->records
$records->summary($filter);                      // count, value, authorities, suppliers, by year and month
$records->top($filter, ProcurementRecords::BY_AUTHORITY, 10);
$records->find('contract', 515556);              // one record in full
```

Over HTTP — the package ships the controllers and **registers no route itself**: the installing application
mounts them in its own routes file, under its own prefix, authentication, rate limit and permission. Three
audiences — the lookups are the public record, read by a signed-in operator or by a program with an API key;
the status names evidence storage keys and run messages, an operator's to read; API access is an
administrator's to manage:

```php
use Kern\Companies\Http\CompaniesRoutes;

// A signed-in operator.
Route::prefix('v1/companies')->middleware(['auth', 'throttle:60,1'])->group(fn () => CompaniesRoutes::lookups());
Route::prefix('v1/companies')->middleware(['auth', 'can:operate'])->group(fn () => CompaniesRoutes::status());

// A program with an API key — stateless: outside the web group (no session, no cookie, no CSRF token).
Route::prefix('api/v1/data/companies')->middleware(CompaniesRoutes::API_KEY_MIDDLEWARE)->group(function () {
    CompaniesRoutes::summary();
    CompaniesRoutes::lookups();
});

// Who may read the API: reads behind the manage permission; changes behind a fresh re-verification too.
Route::prefix('v1/companies')->middleware(['auth', 'can:manage'])->group(function () {
    CompaniesRoutes::access();
    Route::middleware('verify-recent')->group(fn () => CompaniesRoutes::accessChanges());
});
```

TaxOS mounts the session groups in `apps/api/routes/api.php` and the key group in
`apps/api/routes/companies-api.php` (at `/api/v1/data`).

which serves:

```
GET {prefix}/{cui}                            a company's profile (digits, optionally behind "RO"), every year of accounts
GET {prefix}/summary                          record counts per table only (safe to expose publicly)
GET {prefix}?q=…                              search by name or CUI (at least COMPANIES_SEARCH_MIN_TERM_LENGTH)
GET {prefix}?caen=4110&caen_revision=rev2     filter by activity (by registration number; with q=, by name)
GET {prefix}/procurement?<filters>&page=&per_page=   contracts and direct acquisitions, newest first, with where each party is
GET {prefix}/procurement/summary?<filters>    count, value, distinct authorities and suppliers, by year and by month
GET {prefix}/procurement/top/{by}?<filters>&limit=   the most, by value: authorities | suppliers | cpv | localities
GET {prefix}/procurement/{kind}/{id}          one record in full (kind: contract | direct_acquisition); a contract
                                              carries its `lots` [{lot_no, title, value_bani, estimated_value_bani}];
                                              a replaced acquisition carries `superseded_by` {kind, id, number}
GET {prefix}/{cui}/cases                      a company's court cases on record, newest first, and `checked_at`
POST {prefix}/{cui}/cases                     ask the courts' portal again — at most once per company in
                                              COMPANIES_PORTAL_REFRESH_HOURS, whoever asks; 502 when it does not answer
GET {prefix}/places?county=…&locality=…       place names, in any spelling, to their SIRUTA codes
GET {prefix}/status                           per-source ingestion state + record counts
GET {prefix}/status/{source}                  a source's recent run history
```

The procurement `<filters>`, all optional and combined: `supplier`, `authority` (CUIs), `cpv`, `county` and
`locality` (SIRUTA codes) with `side` = `authority` | `supplier` | `either` (where the place is read; default
either), `kind`, `q` (title text, its lot's or procedure's too; at least COMPANIES_SEARCH_MIN_TERM_LENGTH),
`from` / `to` (`YYYY-MM-DD`), `min_value` / `max_value` (lei). For example
`/procurement/top/suppliers?locality=161945&side=authority&from=2025-01-01` — who sold the most to Vaslui's
authorities this year.

Malformed input (an array for `q`, a CAEN that is not 2-4 digits, a CPV not written `########-#`, an unknown
`side`) is answered 422 before anything reaches the database. `per_page` is capped at
COMPANIES_SEARCH_MAX_RESULTS and defaults to COMPANIES_SEARCH_PROFILE_CONTRACTS. Procurement is read as one list
of contracts and direct acquisitions (a UNION over the indexed authority/winner/supplier columns; "either side"
unites what each side's index finds rather than OR-ing them, which would read every record): one count, one sum
by month (the years summed from it), one query for the page's ids, then one query per relation for the page —
the same number however long the page.

### API access: plans, accounts, keys (ADR 0033 §6)

A program reads the lookups with an API key: `Authorization: Bearer <key>`. A key belongs to an **account**,
and an account is held to its **plan**.

- **Plans** (`companies_plans`) — a name, requests a minute and a day, keys an account may hold at once (null
  is no limit for each) and a monthly price that is only shown; nothing is charged. One plan is the default a new account starts on — a partial unique
  index holds that. The migration creates **Registered**, unlimited, as the default.
- **Accounts** (`companies_accounts`) — for now *services*: a program an administrator names (a site that shows
  the register, a script). Blocking an account refuses all its keys at once; unblocking lets them work again.
  People signing in on the public site by an emailed link come with that site.
- **Keys** (`companies_api_keys`) — Sanctum's personal access tokens in the module's own table, with a UUIDv7
  id. A key is `<id>|<secret>`; only the SHA-256 of the secret is stored, so the key is shown once, when it is
  made. `ApiKey::findToken()` accepts only that form, and checks the id is a UUID before it reaches the database.
  A key does not expire: it works until it is revoked or its account is blocked or deleted.
- **Key limit** — `Accounts::issueKey()` locks the account's row, counts its keys and refuses one past the
  plan's `keys_per_account` with a validation error (422), so two keys asked for at once cannot pass it. A
  plan lowered below what an account holds takes no key away; it only stops new ones.
- **Usage** (`companies_api_usage`) — requests answered, per account and day, counted up in place.

`AuthenticateApiKey` answers a missing, unknown or revoked key, or a blocked account's, with the same 401, and
counts those refusals per address: past `COMPANIES_API_FAILED_KEYS_PER_MINUTE` the address gets 429 before any
lookup. It notes a key's `last_used_at` at most once a minute, in one conditional statement.

`MeterApiUsage` holds the account to its plan: requests a minute, and requests a **calendar day** (the
application's time zone — the same day the usage columns count, so what the admin sees is what is enforced). Each
counter is incremented first and then compared, atomically, so parallel requests cannot overshoot. Over a limit:
429 with `Retry-After`, not counted. Every request let through is counted, whatever it is answered.

The admin side (`Access\Services\Plans`, `Access\Services\Accounts`) raises `Access\Events\ApiAccessChanged`
inside each change's transaction — `PlanCreated`, `ApiKeyIssued`, `AccountBlocked`, … with the actor's id and
never a secret. The application describes the keyed API to administrators from its own routes: every route
behind `API_KEY_MIDDLEWARE`, with each controller method's docblock as its description and the backticked names
in it as its query parameters — so a docblock here is also the API's documentation. The package knows no audit trail: TaxOS listens and writes the line
(`App\Companies\RecordApiAccessChange`), and keeps those lines from a reader without `companies.view`
(`App\Companies\HideCompaniesAuditLines`).

```
GET    {prefix}/access                                plans (with account counts), accounts (keys, requests today and 30 days)
GET    {prefix}/access/accounts/{id}                  one account, its keys (never a secret), its usage, the plans
POST   {prefix}/access/plans                          {name, monthlyPriceBani, requestsPerMinute, requestsPerDay, keysPerAccount}
PUT    {prefix}/access/plans/{id}                     the same
POST   {prefix}/access/plans/{id}/default             make it the default
DELETE {prefix}/access/plans/{id}                     refused (422) for the default and a plan in use
POST   {prefix}/access/accounts                       {name, planId}
PUT    {prefix}/access/accounts/{id}                  the same
POST   {prefix}/access/accounts/{id}/block            DELETE to unblock
DELETE {prefix}/access/accounts/{id}                  with its keys and usage
POST   {prefix}/access/accounts/{id}/keys             {name} → {id, secret}, once, Cache-Control: no-store
DELETE {prefix}/access/accounts/{id}/keys/{key}       revoke
```

From the command line:

```bash
php artisan companies:search 12345674
php artisan companies:search "exemplu" --limit=10
```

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

- ANAF's v9 field mapping is **confirmed against a live response** (2026-12-01), isolated in
  `Sources\Anaf`. The data.gov.ro dataset structures (ONRC `OD_*`/`N_*` files, the Ministry of Finance
  `WEB_*_AN` files and their `I1…I20` indicators) are likewise read from the live catalogue and kept in one
  parser each.
- **Financials — the current-year gap.** The Ministry's yearly file covers up to the last completed year;
  a per-CUI live lookup for a filing newer than that is a planned addition and awaits a verified endpoint.
- **CAEN filtering** matches both the *principal* activity (one per company, from ANAF, on `ext_companies`)
  and every *authorised* activity (`ext_company_caen`, from ONRC `OD_CAEN_AUTORIZAT`). The authorised set is
  the heavy one — ~440 MB, ~15 million rows — so it is its own source in the ledger and its own command,
  `companies:import-onrc-activities`, run after the firms (and skipped, like the others, when ONRC has not
  re-issued it): a real weight on the
  database, carried because the record is meant to be complete.
  ONRC's `VER_CAEN_AUTORIZAT` is the CAEN *edition* code from `N_VERSIUNE_CAEN` (verified against the data:
  "2" = Versiunea 2008 = Rev.2, "3" = Versiunea 2025 = Rev.3; "0"/"1" are the pre-Rev.2 1998/2003 editions).
  It is stored verbatim as `caen_version` — lossless — and a Rev.2/Rev.3 filter maps onto it, so
  `byCaen('6820', 'rev3')` narrows the authorised set to Rev.3 too.
- The Monitorul Oficial Partea IV feed is deferred — it is behind a JS-solved anti-bot challenge, and the
  free sources above cover the record without it.
