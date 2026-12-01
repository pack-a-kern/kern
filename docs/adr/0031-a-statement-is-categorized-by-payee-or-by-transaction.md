# ADR 0031 — A statement is categorized by payee or by transaction

**Status:** accepted, 2026-11-30

## Context

When a statement reaches the model round, `ClassifyCounterparties` groups its rows by counterparty and
direction and asks one question per group: a shop paid sixty times is asked about once, and that one
answer is written onto all sixty rows. This is cheap and, for almost every payee, right — a payee
means one thing.

It is wrong for the payee that means two. A company that pays both a salary and a dividend, or a
person's own name under which sit a transfer, a deposit maturing and a loan repaid, can only take a
single label: the group has one answer slot, so whichever category the model picks lands on every one
of that payee's rows. The round already *sends* the distinct statement lines for exactly this payee —
the code has long known the problem — but then discards the resolution by accepting one answer back.

Fixing it by making the per-payee round always split by line would change behaviour for everyone,
including the overwhelming majority for whom one answer per payee is correct and cheapest, and would
forfeit the round's reuse: the one remembered payee default is what lets a weekly shop be answered
once and never asked about again.

## Decision

The person chooses, per import, how the statement is put to the model — a second gate after the
payee-cleaning gate, recorded in the same `classification` preview blob.

- **`ClassificationMode`** has two cases. `payee` is the unchanged way. `transaction` adds the masked
  statement line to the group's identity, so a payee's distinct lines become distinct questions and
  each takes its own category, while rows that say the same thing still collapse into one call —
  "look at each kind of transaction", not "ask about every row".
- **The gate.** `BeginCounterpartyClassification` no longer starts the round; it opens the gate
  (`awaitCategorizationChoice`). `ChooseCategorizationMode` moves the gate from `pending` to the chosen
  mode under the row lock — a compare-and-set, as the payee gate's is, so a double-click starts the
  round once — and dispatches `ProposeRowCategories` in that mode. Switched off installations skip the
  gate (`TURNED_OFF`) as before.
- **One classifier, one parameter.** `batches`, `counterpartyCount`, `classify` and the private
  `groups` take a `byLine` flag; `payee` is `groups` exactly as it was. No second job, service or
  payload shape — the transaction way is the same machinery with the line in the key.
- **By-transaction looks afresh.** In `transaction` mode `ProposeRowCategories` re-examines even rows a
  remembered payee default pre-filled, because reusing the one default is the very thing that would
  flatten a line it does not fit. This is why the mode costs calls on every import and is a deliberate,
  opt-in choice, not the default.
- **The payee default still exists, and means what it always did.** It is the single answer shown on
  the payees screen and used by the payee way and the standing classifier. For a payee with mixed
  lines there is no one right default, so on commit (`WriteStatementRows`) the transaction way keeps
  the *first* line's category, and only when the payee has none yet (`onlyWhenUndecided`) — a later
  import never clobbers it. The payee way is untouched: last-wins, always, as before. Either way the
  per-line categories ride on each row into its own transaction split, so what the model said about a
  line survives regardless of what the payee default becomes; a person editing one transaction, or the
  payee default on the payees screen, behaves exactly as it did.

A consequence worth stating: the suggestions progress bar is now filled by the counterparties or lines
answered, not by whole calls — a round is often one large call, and a bar that only moved when a call
landed sat dead and then jumped. While the calls are being planned, or before the first lands, the bar
animates rather than sitting at a stuck sliver.

## Consequences

- A payee that genuinely means two things can be categorized correctly at import, without hand-editing
  every line, for anyone who chooses the transaction way.
- That way costs more model calls and does not reuse the remembered default, so it re-asks on every
  import. This is the price of looking at each line and is why it is opt-in.
- The choice is per import and not remembered as a preference; "ask again" re-runs in the import's
  chosen mode. A later default, if wanted, is a small follow-up.
- No schema change: the mode and the gate live in the existing encrypted `classification` blob.
