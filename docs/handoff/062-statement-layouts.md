# 062 — Known statement layouts: a PDF read by its own shape

**Milestone:** (outside the milestones) **Status:** built, PDF only.
**Date:** 2026-12-18

## Why

Some banks print a PDF that neither reading path handles well. The local reader guesses a table from
word positions and, on a long statement with detail lines under each payment, takes a disclaimer for
the header. The AI converter reads only part of it. Both get the counterparty wrong where the bank's
CSV export leaves it out entirely.

A bank that prints every statement the same way can be described once. That description is data —
`packages/tax-romania/config/statement_layouts.php` — and one generic reader follows it. No bank is
named in code, and adding a bank means adding an entry, not a parser.

## The flow

1. `ReadStatementFile` always calls `check` with every layout's `reading` and `bank`
   (`StatementLayouts::readings()`). The processing service (`recognise`) answers with the key of the
   first layout whose **masthead names its bank** and whose header line a page prints, or none.
2. **Recognised:** the file is parsed by that layout (`parse` with `layout`), and:
   - nothing goes to the AI: no conversion, no column suggestion, no bank guess;
   - the bank is the layout's BIC prefix (`GuessStatementBank::fromAnswer`), `bank_source = LAYOUT`;
   - the form is the layout's own `form`, `mapping_source = LAYOUT`;
   - the preview keeps `layout`, so `ApplyColumnMapping` reads the file again by the same layout.
3. **Not recognised:** exactly as before — a PDF may go to the converter, then the AI suggests a form.

A person still confirms the form against the preview; a layout fills it in, it does not skip it.

## Recognising a layout: the masthead

The masthead is the bank's block atop the first page: from the top down to the first line that
ends it (`masthead_ends`, e.g. `Balance summary`), a `sections` line, or the header. It is printed
before any transaction, so nothing in a payment's description can be read into it; a page with no
such end has no masthead, and the file is no layout.

- **Bank:** the masthead must print the layout's BIC, or an IBAN whose bank part is the BIC's first
  four letters (`RO.. REVO …`). The table header alone never decides — another bank may name its
  columns the same.
- **Holder:** the first masthead line with words left of the `holder_left_of` column (`IBAN`) — the
  account holder's name beside their account. Returned by `parse` as `holder`, kept in the
  encrypted preview, never logged. It is the payee of the holder's own money (`StatementParties`).

## What the reader does (`apps/processing/.../statements/layout.py`)

- Words are grouped into lines by their `top` (`layout_line_tolerance_pt`).
- The header is matched with whitespace squashed; each header word's span becomes a column.
- A word belongs to the column it overlaps most, else the one it starts in.
- A table ends at a `table_ends` prefix, or at a line that does not start at a column's left edge
  (`layout_alignment_tolerance_pt`) — which is how the page footer is left out.
- `sections` prefixes start a new section. `currency_title` (`{currency} Statement`) reads the page's
  currency, written into an extra column (`currency_column`) on every row — so a statement holding
  several accounts keeps each line's currency.
- **Balance check:** where `balance` is set, every transaction must move the printed balance by its
  amount, per section and currency. A mismatch refuses the file (`BALANCE_MISMATCH`), because a
  table read wrong is worse than no import.

## Own money

`own_money.lines` names the lines that only move the taxpayer's own money — a top-up from their own
card, an exchange between their own currencies. Its payee is the holder, as the statement's masthead
names them (`StatementParties`): what the bank writes under it is their own card (`From: *1234`),
not someone paid. The mapping screen shows a checkbox for them, ticked by default:

- **ticked** — imported under `own_money.category` (a code from `TaxCategoryCatalogue`, e.g.
  `TRANSFER`), with `proposal_source = LAYOUT`. That source is *settled*
  (`RowProposalSource::settled()`), like a person's own answer, so no round of suggestions replaces it;
- **unticked** — staged with `included = false` and counted in `excluded_count`; a person can still
  tick one in on the review screen.

Lines are matched by their prefix, case- and accent-insensitively (`LabelKey`). Add more once seen in
a real statement; never guess them.

## Payees

Two optional form fields, both shown (and removable) on the mapping screen:

- `counterparty_ends_at` — one character. The bank appends something after the payee's name
  (`To: name, IBAN`, `name, city`); the name is what comes before the *last* one
  (`StatementForm::counterpartyName`). Keeps IBANs and account ids out of the ledger and the model.
- `bank_lines` — what the bank's own charges start with (`Premium plan fee`). They print no payee; the
  payee becomes the import's bank, by name from the banks directory (`StatementParties`).

The builder applies both, so the mapping preview shows exactly what the import stages.

## Adding a layout

1. Read a real statement with the probe in the tests (`tests/statements/pdfs.py` builds positioned
   PDFs; keep real files out of the repo) and note the header words, the date shape, the detail labels.
2. Add an entry: `bank` (BIC of a bank in the directory, printed in the masthead), `reading`
   (`masthead_ends`, optional `holder_left_of`, header, optional
   currency title/column, table ends, sections, balance columns and separators), `form` (the same
   shape the mapping screen sends — validated by `ValidatesStatementForm`), optional `own_money`.
3. `StatementLayouts` refuses a broken entry at first use (`InvalidStatementLayoutException`): no bank,
   no header, a date format the parser does not read, an own-money category that does not exist.
   The test *ships only layouts whose form the mapping screen would accept* runs every shipped entry.

All test data is made up — no real names, card numbers or transaction ids.

## Not done

- CSV exports are read as before; a layout is PDF only.
- Savings-pocket lines are not yet in `own_money` — only the top-up and exchange lines seen so far.
