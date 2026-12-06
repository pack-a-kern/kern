# ADR 0032 — Companies are a package of their own: the public record of a Romanian company, apart from the taxpayer

**Status:** proposed
**Date:** 2026-12-01
**Concerns:** a new `kern/companies` package; `kern/legislation` (the way out to official sources);
`kern/platform` (object storage, scheduling, the browser worker); `kern/tax-romania` (the taxpayer, who
links to a company but does not own its public record)

## Context

A Romanian company leaves a public trail across several official registers — its identity and officers at
ONRC, its yearly accounts at the Ministry of Finance, its VAT and activity standing at ANAF, the public
contracts it wins through SEAP, its insolvency in the Bulletin, its court cases on the courts' portal. The
app has no notion of any of it: a counterparty on a statement is a name and, at best, a CUI typed by hand.

Three things are wanted, and they are not what a taxpayer is:

1. **The public record of a company**, the same for everyone — identity, accounts, tax standing, public
   contracts, insolvency and litigation — keyed by **CUI**, read from official sources, kept as evidence,
   never typed. It belongs to no tenant.
2. **A fast lookup and search** over that record: a company by CUI in one hop, by name despite spelling,
   with its accounts and the contracts it has won to hand.
3. **A record that also stands alone.** The same code must serve this installation and run as its own
   service for someone who has only the company data in mind, with its own storage and its own schedule.

### The sources, as observed on 2026-12-01

Each below was requested from this environment on the date above; nothing is assumed.

| Source | What it holds | How it answers | Cost / access |
|---|---|---|---|
| data.gov.ro (ONRC firms, MF accounts, SEAP) | identity, legal form, status, CAEN, yearly accounts, procurement exports | bulk files (CSV / XLSX) | free, OGL-ROU-1.0 / CC-BY-4.0 |
| ANAF VAT web service (v9) | VAT, inactivity, split-VAT, cash-VAT, e-Invoice standing | JSON, no auth, ≤100 CUIs per call, ≤1 request/second | free |
| ANAF `/bilant` | accounts per CUI and year | JSON | free |
| e-licitatie `api-pub/*` | tenders, direct acquisitions, winners — searchable by CUI | JSON, no auth | free, OGL-ROU-1.0 |
| Insolvency Bulletin (BPI) | insolvency, carrying the court case number for a CUI | lookup, free account | free (the act text is paid) |
| courts' portal (`CautareDosare`) | cases, parties by **name**, hearings | SOAP over HTTP, no auth, one filter required, ≤1000 cases per call | free |

Two sources were weighed and left out of the first version:

- **The Official Gazette, Part IV** (company notices). Its daily index of issues is free, but the notice
  bodies sit behind an interactive human-check that only a real browser passes, and buy only same-day
  latency. The same incorporations and dissolutions arrive free, a little later, from ONRC open data.
- **ONRC RECOM** (administrators, shareholders, ownership). The only source for the people behind a
  company, and it is paid and contractual — and it is personal data. It belongs to a later, gated phase.

### CAEN has two live revisions at once

The activity code is not a stable string. **CAEN Rev.3** (Ordin INS 377/2024) replaced **Rev.2** on
1 January 2025, and existing companies carry their old code until a transition deadline years away, so both
revisions are in the wild together. A code read from an old set of accounts is Rev.2; a recent registration
is Rev.3; the official correspondence between them is not everywhere one-to-one. A single `caen` string
would silently mix two vocabularies.

### Where the law draws the line

A register being public does not make it a reusable's to republish: the official source's lawful basis does
not pass to whoever copies the data. Company facts — a name, a CUI, accounts, a contract won, a case
number — carry no such weight. The people do: an officer's name, and above all anything more about a
natural person (personal numeric code, date of birth, home address, identity document, signature), is
personal data a reuser processes on its own basis, which Romanian supervision has minimised and fined
hard. Court parties are the sharpest case — a search by company name returns the names of the individuals
in each case alongside it.

## Decision

1. **A package of its own, holding the market's record, not the tenant's.** `kern/companies` owns global
   `ext_`-prefixed tables — not tenant-scoped, not encrypted, kept as evidence — exactly as
   `kern/investments` owns what is on the market (ADR 0025). The link from a taxpayer to a company stays
   tenant-side in `kern/tax-romania`; the company record is shared and read-only to it.

2. **The environment sits behind four interfaces, so the package runs embedded or standalone from one
   codebase.** Its core depends only on an object store, an HTTP fetcher, a job runner and a database —
   never on a concrete service. Two bindings satisfy them:
   - *embedded*: the platform's object storage, `kern/legislation`'s allow-listed fetcher, the platform's
     scheduled-task runner and the shared Postgres.
   - *standalone*: a filesystem or a bucket of its own, a plain fetcher, a console worker and its own
     Postgres.
   Nothing environment-specific is imported directly; the binding is chosen by configuration.

3. **Postgres is both the store and the search.** The record is read fast without a second engine: a CUI is
   a key; a name is searched through a trigram index and a full-text vector despite diacritics, legal form
   and prefixes; the one large table, procurement, is partitioned by year and summed into a per-company
   aggregate so a profile never scans it; raw responses are kept in the object store, not the hot tables.
   A search-engine adapter is left as a seam for an installation that wants it, not a dependency. Every
   Postgres-only statement is guarded so the SQLite test lane still migrates.

4. **The watcher is one scheduled task dispatching many runners.** A single entry on the tasks page runs
   per-source runner jobs, each recorded in the run ledger — the page-by-page queuing of ADR 0024, on the
   watch cadence of ADR 0026. It watches only the **bulk** sources — the ONRC snapshot, the e-licitatie
   increment, the Bulletin list — and emits `registered` / `closed` / `insolvent` events from their diffs.
   It does not poll the whole register.

5. **Live standing is pulled on demand, not swept.** ANAF VAT standing is fetched for a single CUI when a
   company is looked at and cached with a configured life, so only companies someone reads are ever
   fetched; a small flagged set may be refreshed by the scheduled task, batched to the service's limit.
   The courts' portal is queried live from the company page when asked for, never scheduled and never
   warehoused in bulk.

6. **CAEN is a versioned reference, not a string.** A reference table holds each class with its revision and
   its correspondence to the other; every stored code carries which revision it is in; a normaliser resolves
   a query in one revision against companies coded in the other.
   *Amended 2026-12-04:* the correspondence table and the cross-revision normaliser are not built — the
   correspondence has no clean open source, and nothing read it. A company's principal code takes its revision
   from the company's own ONRC list of authorised activities (which states it), else from the nomenclature.

7. **The courts' portal, first version, stores only what is not personal.** For a company's cases table we
   keep the case number, its date, the *count* of parties and the company's own standing in the case —
   nothing about the natural persons in it. Party names are shown live in context when asked, never stored.
   Attaching cases to a CUID with confidence uses the case number the Bulletin already pairs with a CUI,
   rather than guessing by name.

8. **Everything an installation decides is an environment variable the package documents.** Each source
   URL, rate limit, batch size, cache life, bucket and feature toggle is read from the environment and
   declared in the package's own example file (ADR 0017). No URL, limit or default is written in the code.

9. **Phases, drawn on the legal line.**
   - *Phase 1* — identity, accounts, tax standing, procurement, CAEN, and the non-personal case counts.
     Free sources, open licences, no personal data.
   - *Phase 2* — the watcher and its events.
   - *Phase 3*, gated — the people behind a company (paid ONRC) and full case detail. Each needs its own
     lawful-basis assessment, a data-protection impact assessment, a suppression that reaches a record no
     tenant owns, and its own ADR before a line of it is written.

## Consequences

- Phase 1 ships with no personal-data processing and no paid source: the risk and the cost both live in
  Phase 3, behind a gate.
- The package runs in the stack and as its own service from one codebase, because every piece of the
  environment it touches is an interface with two bindings.
- Reads are fast on Postgres alone; a search engine becomes an option an installation turns on, not an
  assumption baked into the design.
- A company's litigation appears as counts and a standing, not as a list of people, until a later ADR opens
  that gate — and the courts' portal, which carries no CUI, forces a name-normalisation step rather than a
  raw string match.
- The activity code is honest about which vocabulary it speaks, so a Rev.2 figure and a Rev.3 figure are
  never silently merged.
- Same-day company notices are given up for now; they return only if the Gazette's gate is worth a browser
  and the latency is ever needed.
