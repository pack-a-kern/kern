"""Reading a PDF statement whose layout is known, by where its words sit on the page.

## Why a second way of reading a PDF

The general reader (`parse._read_pdf`) asks pdfplumber for tables. That works for a statement drawn
as a grid and fails for one laid out like a printed page: no ruling lines, columns held apart by
position alone, each transaction a line followed by its detail lines. Some banks' own PDFs are the
second kind, and read as a "table" they come apart into a disclaimer taken for a header and a dozen
columns of word fragments.

A layout says what to look for instead — the header line's words, the title a section's currency is
printed in, the lines that end a table — and this reads the page from that. Which bank a layout
describes, and how its columns map to a transaction, are the caller's: nothing here names a bank,
and nothing here decides what a column means.

## Which layout a PDF is in

By the masthead: the block the bank prints at the top of the first page, above the first line the
layout names as its end (a summary's title, a section, the header). That block is the bank's own
and comes before any transaction, so nothing a payment's description says can be read into it.
A layout is the PDF's when its masthead names the layout's bank — its BIC, or an IBAN whose bank
part is the BIC's — and a page prints its header line. A header alone is shared by any bank that
names its columns the same, so it never decides.

The masthead also names the account holder, beside the account: the first of its lines with words
to the left of the column the layout names (`holder_left_of`, the "IBAN" column).

## How

- A page's words are grouped into lines by where they sit vertically.
- The header line is found by its words, letter-spacing ignored, and gives each column its span.
- Every later word goes to the column whose header it sits under; a word under no header, to the
  column it starts in.
- A line that starts at no column's left edge is not part of the table — a page footer, a
  disclaimer — and neither is anything after it on that page. Nor is anything after a line the
  layout names as a table's end.
- A section title gives the currency of the lines below it, as an extra column, until the next.

## What is checked

When the layout names its balance column, every transaction's balance must be the previous one's,
less what went out and plus what came in, within each section and currency. A line read wrong or
missed breaks that, and the file is refused (`BalanceMismatchError`) rather than imported short.

Money out and money in are read as amounts, whatever sign a bank prints beside them: the column
says the direction, not the sign.

What it cannot see is a line with no balance before or after it to disagree with: the first line
of a section, or lines on a page whose header was not found — that page yields nothing, and if it
is the last of a section, no later balance is there to notice. A layout whose bank does not print
its header on every page is not one this reader takes.
"""

import re
from dataclasses import dataclass
from decimal import Decimal, InvalidOperation
from typing import TYPE_CHECKING, Annotated

from pydantic import BaseModel, ConfigDict, Field, StringConstraints, model_validator

from processing.statements.config import StatementParseSettings
from processing.statements.errors import BalanceMismatchError, NoTableError
from processing.statements.shapes import is_date

if TYPE_CHECKING:
    from pdfplumber.page import Page
    from pdfplumber.pdf import PDF

_CURRENCY_PLACEHOLDER = "{currency}"
_CURRENCY_CODE = r"(?P<currency>[A-Z]{3})"

# What a layout's text may be: a header phrase, a column's name, the start of a line.
# Stripped first, so a phrase of spaces is refused rather than matching every line.
_Phrase = Annotated[str, StringConstraints(strip_whitespace=True, min_length=1, max_length=40)]
_Line = Annotated[str, StringConstraints(strip_whitespace=True, min_length=1, max_length=80)]


class BalanceColumns(BaseModel):
    """Which header columns carry the running balance and the two amounts, and how they are
    written — so the balance can be checked without anything here deciding what else they mean."""

    model_config = ConfigDict(frozen=True, extra="forbid")

    balance: _Phrase
    debit: _Phrase
    credit: _Phrase
    decimal_separator: str = Field(min_length=1, max_length=1)
    thousands_separator: str = Field(default="", max_length=1)


class StatementLayout(BaseModel):
    """A known statement layout, as the caller's configuration describes it."""

    model_config = ConfigDict(frozen=True, extra="forbid")

    key: str = Field(pattern=r"^[a-z0-9_]{1,40}$")
    # The issuing bank's BIC, which the masthead must name — see "Which layout a PDF is in".
    bank: str = Field(pattern=r"^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$")
    # The lines that end the first page's masthead, besides a section and the header.
    masthead_ends: list[_Line] = Field(min_length=1, max_length=10)
    # The word heading the column the holder's name sits left of: "IBAN". None: no holder is read.
    holder_left_of: _Phrase | None = None
    # The header line, phrase by phrase, in order: "Money out" is one column.
    header: list[_Phrase] = Field(min_length=2, max_length=12)
    # The title a section's currency is printed in, as "{currency} Statement".
    currency_title: _Line | None = None
    # The name the currency column is given, when a title gives one.
    currency_column: _Phrase | None = None
    # Lines that end the table on their page: "Reverted from …".
    table_ends: list[_Line] = Field(default_factory=list[str], max_length=10)
    # Lines that open a new section, whose balance runs on its own: "Account transactions from …".
    sections: list[_Line] = Field(default_factory=list[str], max_length=10)
    balance: BalanceColumns | None = None

    @model_validator(mode="after")
    def _consistent(self) -> StatementLayout:
        if (self.currency_title is None) != (self.currency_column is None):
            raise ValueError("A currency title and the column it fills come together.")

        if self.currency_title is not None and _CURRENCY_PLACEHOLDER not in self.currency_title:
            raise ValueError("A currency title says where the currency is: {currency}.")

        if self.balance is not None:
            named = {self.balance.balance, self.balance.debit, self.balance.credit}

            if not named <= set(self.header):
                raise ValueError("The balance check names columns of the header.")

        return self

    @property
    def columns(self) -> list[str]:
        """The table's columns as read: the header's, and the currency's when a title gives it."""
        return [*self.header, *([self.currency_column] if self.currency_column else [])]


@dataclass(frozen=True)
class _Word:
    text: str
    x0: float
    x1: float
    top: float


@dataclass(frozen=True)
class _Span:
    x0: float
    x1: float


def recognise(
    pdf: PDF, layouts: list[StatementLayout], settings: StatementParseSettings
) -> str | None:
    """The key of the first layout whose bank the masthead names and whose header a page prints,
    or None."""
    for layout in layouts:
        if _names_bank(_masthead(pdf, layout, settings), layout.bank) and _prints_header(
            pdf, layout, settings
        ):
            return layout.key

    return None


def read_holder(pdf: PDF, layout: StatementLayout, settings: StatementParseSettings) -> str | None:
    """The account holder's name as the masthead prints it, or None where it names none."""
    if layout.holder_left_of is None:
        return None

    masthead = _masthead(pdf, layout, settings)
    column = _squashed(layout.holder_left_of)
    edge = next(
        (word.x0 for line in masthead for word in line if _squashed(word.text) == column), None
    )

    if edge is None:
        return None

    for line in masthead:
        words = [word.text for word in line if word.x1 <= edge]

        if words:
            return " ".join(words)

    return None


def _masthead(
    pdf: PDF, layout: StatementLayout, settings: StatementParseSettings
) -> list[list[_Word]]:
    """The first page's lines above the first that ends the masthead — none, where no line does,
    because a block with no end in sight cannot be told apart from what follows it."""
    if not pdf.pages:
        return []

    ends = [_squashed(line) for line in (*layout.masthead_ends, *layout.sections)]
    lines: list[list[_Word]] = []

    for line in _lines(pdf.pages[0], settings):
        text = _squashed(" ".join(word.text for word in line))

        if any(text.startswith(end) for end in ends) or (
            _header_spans(line, layout.header) is not None
        ):
            return lines

        lines.append(line)

    return []


def _names_bank(masthead: list[list[_Word]], bic: str) -> bool:
    """Whether a masthead line prints this BIC, or an IBAN whose bank part is the BIC's own."""
    names = re.compile(rf"{re.escape(bic[:8])}|[A-Z]{{2}}\d{{2}}{re.escape(bic[:4])}")

    return any(names.search(_squashed("".join(word.text for word in line))) for line in masthead)


def _prints_header(pdf: PDF, layout: StatementLayout, settings: StatementParseSettings) -> bool:
    return any(
        _header_spans(line, layout.header) is not None
        for page in pdf.pages
        for line in _lines(page, settings)
    )


def read_with_layout(
    pdf: PDF, layout: StatementLayout, settings: StatementParseSettings
) -> list[list[str]]:
    """The statement's lines as rows of the layout's columns, the header first.

    Raises `NoTableError` when no page prints the header, and `BalanceMismatchError` when the
    running balance does not add up.
    """
    title = _title_pattern(layout.currency_title)
    ends = [_squashed(line) for line in layout.table_ends]
    sections = [_squashed(line) for line in layout.sections]
    rows: list[list[str]] = []
    currency = ""
    section = 0
    # The section each row was read in, kept beside the rows for the balance check.
    row_sections: list[int] = []
    found = False

    for page in pdf.pages:
        spans: list[_Span] | None = None

        for line in _lines(page, settings):
            text = _squashed(" ".join(word.text for word in line))

            if title is not None and (match := title.match(text)) is not None:
                currency = match.group("currency")

                continue

            if any(text.startswith(prefix) for prefix in sections):
                section += 1

            header = _header_spans(line, layout.header)

            if header is not None:
                spans = header
                found = True

                continue

            if spans is None:
                continue

            if any(text.startswith(prefix) for prefix in ends) or not _starts_a_column(
                line[0], spans, settings
            ):
                # The rest of the page is not the table: a footer, or a section the layout skips.
                spans = None

                continue

            cells = _cells(line, spans)
            rows.append([*cells, *([currency] if layout.currency_column else [])])
            row_sections.append(section)

    if not found:
        raise NoTableError("No page prints the statement's header line.")

    if layout.balance is not None:
        _check_balance(rows, row_sections, layout)

    return [layout.columns, *rows]


def _lines(page: Page, settings: StatementParseSettings) -> list[list[_Word]]:
    """The page's words, grouped into lines top to bottom, each line left to right."""
    words = sorted(
        (
            _Word(str(word["text"]), float(word["x0"]), float(word["x1"]), float(word["top"]))
            for word in page.extract_words()
        ),
        key=lambda word: (word.top, word.x0),
    )
    lines: list[list[_Word]] = []

    for word in words:
        if lines and word.top - lines[-1][0].top <= settings.layout_line_tolerance_pt:
            lines[-1].append(word)
        else:
            lines.append([word])

    return [sorted(line, key=lambda word: word.x0) for line in lines]


def _squashed(text: str) -> str:
    """Text with its whitespace gone: a PDF spaces letters apart as freely as it joins words."""
    return re.sub(r"\s+", "", text)


def _title_pattern(title: str | None) -> re.Pattern[str] | None:
    if title is None:
        return None

    before, _, after = _squashed(title).partition(_CURRENCY_PLACEHOLDER)

    return re.compile(f"^{re.escape(before)}{_CURRENCY_CODE}{re.escape(after)}$")


def _header_spans(line: list[_Word], header: list[str]) -> list[_Span] | None:
    """Each header phrase's horizontal span, when this line is exactly the header — else None."""
    phrases = [_squashed(phrase) for phrase in header]

    if _squashed("".join(word.text for word in line)) != "".join(phrases):
        return None

    spans: list[_Span] = []
    words = iter(line)

    for phrase in phrases:
        read = ""
        first: _Word | None = None
        last: _Word | None = None

        while read != phrase:
            word = next(words, None)

            if word is None or not phrase.startswith(read + word.text):
                return None

            first = first or word
            last = word
            read += word.text

        if first is None or last is None:
            return None

        spans.append(_Span(first.x0, last.x1))

    return spans


def _starts_a_column(word: _Word, spans: list[_Span], settings: StatementParseSettings) -> bool:
    return any(abs(word.x0 - span.x0) <= settings.layout_alignment_tolerance_pt for span in spans)


def _column_of(word: _Word, spans: list[_Span]) -> int:
    """The column a word belongs to: the header it sits under the most, else the one it starts in.

    Overlap first, because an amount is printed flush right under its header and starts left of it;
    a word under no header — the rest of a description — belongs to the column whose span starts
    before it.
    """
    overlaps = [min(word.x1, span.x1) - max(word.x0, span.x0) for span in spans]
    best = max(range(len(spans)), key=lambda index: overlaps[index])

    if overlaps[best] > 0:
        return best

    started = [index for index, span in enumerate(spans) if span.x0 <= word.x0]

    return started[-1] if started else 0


def _cells(line: list[_Word], spans: list[_Span]) -> list[str]:
    cells: list[list[str]] = [[] for _ in spans]

    for word in line:
        cells[_column_of(word, spans)].append(word.text)

    return [" ".join(words) for words in cells]


def _check_balance(rows: list[list[str]], sections: list[int], layout: StatementLayout) -> None:
    """Every transaction's balance follows from the one before it, per section and currency."""
    balance = layout.balance

    if balance is None:
        return

    index = {name: position for position, name in enumerate(layout.header)}
    currency_at = len(layout.header) if layout.currency_column else None
    previous: dict[tuple[int, str], Decimal] = {}
    transaction = 0

    for row, section in zip(rows, sections, strict=True):
        if not is_date(row[0]):
            continue

        transaction += 1
        key = (section, row[currency_at] if currency_at is not None else "")
        after = _amount(row[index[balance.balance]], balance)

        if after is None:
            # Nothing to check against, and nothing to check the next one against either.
            previous.pop(key, None)

            continue

        before = previous.get(key)
        out = abs(_amount(row[index[balance.debit]], balance) or Decimal(0))
        came = abs(_amount(row[index[balance.credit]], balance) or Decimal(0))

        if before is not None and before - out + came != after:
            raise BalanceMismatchError(
                f"The statement's balance does not add up at transaction {transaction}."
            )

        previous[key] = after


def _amount(cell: str, balance: BalanceColumns) -> Decimal | None:
    """A cell as a number under the layout's separators; None when it holds none."""
    kept = re.sub(
        f"[^0-9{re.escape(balance.decimal_separator + balance.thousands_separator)}-]", "", cell
    )

    if balance.thousands_separator:
        kept = kept.replace(balance.thousands_separator, "")

    kept = kept.replace(balance.decimal_separator, ".")

    if kept in ("", "-", "."):
        return None

    try:
        return Decimal(kept)
    except InvalidOperation:
        return None
