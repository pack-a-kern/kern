"""Reading a PDF statement by its known layout (`processing.statements.layout`).

Every statement here is drawn in the test with made-up payments. The layout below is shaped like a
bank's own printed PDF — no ruling lines, a header line per page, detail lines under each payment,
the currency in a section title — which is the kind the general reader takes apart.
"""

import json

import pytest
from fastapi.testclient import TestClient
from pydantic import ValidationError

from processing.statements import (
    BalanceMismatchError,
    NoTableError,
    check_statement,
    parse_statement,
)
from processing.statements.layout import StatementLayout

from .pdfs import Placed, positioned_pdf

_TOKEN = "test-shared-secret-token"

_LAYOUT = {
    "key": "printed",
    "bank": "EXAMROBB",
    "masthead_ends": ["Balance summary"],
    "holder_left_of": "IBAN",
    "header": ["Date", "Description", "Money out", "Money in", "Balance"],
    "currency_title": "{currency} Statement",
    "currency_column": "Currency",
    "table_ends": ["Reverted from"],
    "sections": ["Account transactions from"],
    "balance": {
        "balance": "Balance",
        "debit": "Money out",
        "credit": "Money in",
        "decimal_separator": ".",
        "thousands_separator": ",",
    },
}

_DATE, _TEXT, _OUT, _IN, _BALANCE = 43.0, 125.0, 335.0, 417.0, 500.0


def _layout(**changes: object) -> StatementLayout:
    return StatementLayout.model_validate({**_LAYOUT, **changes})


def _head(currency: str, top: float = 60.0) -> list[Placed]:
    """A page's title, its section line and the header line, from `top` down."""
    return [
        (414.0, top, f"{currency} Statement"),
        (40.0, top + 40, "Account transactions from Jan 1, 2026 to Mar 31, 2026"),
        (_DATE, top + 60, "Date"),
        (_TEXT, top + 60, "Description"),
        (_OUT, top + 60, "Money out"),
        (_IN, top + 60, "Money in"),
        (_BALANCE, top + 60, "Balance"),
    ]


def _payment(top: float, date: str, text: str, out: str, came: str, balance: str) -> list[Placed]:
    placed: list[Placed] = [(_DATE, top, date), (_TEXT, top, text), (_BALANCE, top, balance)]

    if out:
        placed.append((_OUT, top, out))

    if came:
        placed.append((_IN, top, came))

    return placed


# The bank's block atop the first page: the holder beside their account, the bank's own codes.
_MASTHEAD: list[Placed] = [
    (40.0, 70.0, "Example Holder"),
    (353.0, 70.0, "IBAN RO00EXAM0000000000000000"),
    (353.0, 82.0, "BIC EXAMROBB"),
]


def _statement(
    second_balance: str = "140.00 RON",
    masthead: list[Placed] = _MASTHEAD,
    description: str = "Card payment",
) -> bytes:
    """Two pages: RON then EUR, a footer on each, and a reverted section that is not read."""
    ron = [
        *masthead,
        *_head("RON"),
        *_payment(160.0, "Jan 5, 2026", description, "10.00 RON", "", "90.00 RON"),
        (_TEXT, 170.0, "To: Example Shop"),
        *_payment(
            185.0, "Jan 6, 2026", "Transfer from Example Payee", "", "50.00 RON", second_balance
        ),
        (_TEXT, 195.0, "From: Example Payee"),
        # The footer starts at no column: the table ends above it.
        (85.0, 700.0, "Report a lost card from the app"),
        (40.0, 760.0, "Example Bank footer line"),
    ]
    eur = [
        *_head("EUR"),
        *_payment(160.0, "Feb 1, 2026", "Exchanged to EUR", "", "20.00 EUR", "20.00 EUR"),
        (40.0, 300.0, "Reverted from Jan 1, 2026 to Mar 31, 2026"),
        (_DATE, 320.0, "Start date"),
        (_TEXT, 320.0, "Description"),
        *_payment(340.0, "Jan 7, 2026", "Card payment", "5.00 EUR", "", ""),
    ]

    return positioned_pdf([ron, eur])


# --- Recognising ---


def test_recognises_a_pdf_printed_in_a_known_layout() -> None:
    assert check_statement(_statement(), None, [_layout()]).layout == "printed"


def test_a_pdf_in_no_known_layout_is_recognised_as_none() -> None:
    other = _layout(key="other", header=["Booking date", "Details", "Amount"], balance=None)

    assert check_statement(_statement(), None, [other]).layout is None
    assert check_statement(_statement()).layout is None


def test_a_pdf_whose_masthead_names_another_bank_is_not_that_layout() -> None:
    # Another bank naming its columns the same is still another bank.
    other_bank = _layout(bank="OTHRROBB")

    assert check_statement(_statement(), None, [other_bank]).layout is None
    assert check_statement(_statement(), None, [other_bank, _layout()]).layout == "printed"


def test_a_bank_named_only_in_a_payment_does_not_make_the_layout() -> None:
    nameless: list[Placed] = [(40.0, 70.0, "Example Holder")]
    statement = _statement(masthead=nameless, description="Transfer EXAMROBB RO00EXAM0000000000")

    assert check_statement(statement, None, [_layout()]).layout is None


@pytest.mark.parametrize(
    "masthead",
    [[(353.0, 82.0, "BIC EXAMROBB")], [(353.0, 70.0, "IBAN RO00 EXAM 0000 0000 0000 0000")]],
)
def test_the_bank_is_named_by_its_bic_or_by_an_iban_of_it(masthead: list[Placed]) -> None:
    assert check_statement(_statement(masthead=masthead), None, [_layout()]).layout == "printed"


def test_reads_the_holder_beside_the_account_and_never_from_the_title() -> None:
    assert parse_statement(_statement(), layout=_layout()).holder == "Example Holder"
    assert parse_statement(_statement(), layout=_layout(holder_left_of=None)).holder is None


def test_a_file_that_is_not_a_pdf_has_no_layout() -> None:
    checked = check_statement(b"Data;Suma\n05.03.2026;10,00\n", None, [_layout()])

    assert (checked.file_format, checked.layout) == ("CSV", None)


# --- Reading ---


def test_reads_each_word_into_the_column_it_sits_under() -> None:
    statement = parse_statement(_statement(), layout=_layout())

    assert statement.headers == [
        "Date",
        "Description",
        "Money out",
        "Money in",
        "Balance",
        "Currency",
    ]
    assert statement.rows[0] == ["Jan 5, 2026", "Card payment", "10.00 RON", "", "90.00 RON", "RON"]
    assert statement.rows[2] == [
        "Jan 6, 2026",
        "Transfer from Example Payee",
        "",
        "50.00 RON",
        "140.00 RON",
        "RON",
    ]


def test_keeps_detail_lines_under_the_payment_they_belong_to() -> None:
    rows = parse_statement(_statement(), layout=_layout()).rows

    assert rows[1] == ["", "To: Example Shop", "", "", "", "RON"]
    assert rows[3] == ["", "From: Example Payee", "", "", "", "RON"]


def test_takes_each_section_currency_from_its_title() -> None:
    rows = parse_statement(_statement(), layout=_layout()).rows

    assert [row[5] for row in rows if row[0]] == ["RON", "RON", "EUR"]


def test_leaves_out_the_page_footer_and_a_section_the_layout_ends_at() -> None:
    texts = [row[1] for row in parse_statement(_statement(), layout=_layout()).rows]

    assert "Report a lost card from the app" not in " ".join(texts)
    assert "Example Bank footer line" not in " ".join(texts)
    # The reverted payment of 5.00 EUR is not a payment.
    assert len([row for row in parse_statement(_statement(), layout=_layout()).rows if row[0]]) == 3


def test_describes_the_date_column_by_its_month_first_shape() -> None:
    from processing.statements.config import StatementParseSettings
    from processing.statements.parse import describe_columns

    columns = describe_columns(
        parse_statement(_statement(), layout=_layout()), StatementParseSettings()
    )

    assert columns[0]["shape"] == "date MONTH D, YYYY"
    assert columns[5]["shape"] == "currency code"


def test_groups_the_detail_labels_by_the_direction_of_the_money() -> None:
    groups = parse_statement(_statement(), layout=_layout()).labels_by_amount_column
    labels = {group["amount_column"]: group["labels"] for group in groups}

    assert labels[2] == [{"label": "To", "seen_in_percent": 100}]
    # Two payments came in, and only the transfer names who sent it.
    assert labels[3] == [{"label": "From", "seen_in_percent": 50}]


# --- The balance ---


def test_refuses_a_statement_whose_balance_does_not_add_up() -> None:
    with pytest.raises(BalanceMismatchError) as refused:
        parse_statement(_statement(second_balance="141.00 RON"), layout=_layout())

    # Named by its place in the file, never by an amount or a name in it.
    assert str(refused.value) == "The statement's balance does not add up at transaction 2."


def test_each_section_and_currency_keeps_its_own_balance() -> None:
    # A second account's section starts again from its own balance, which is no mismatch.
    page = [
        *_head("RON"),
        *_payment(160.0, "Jan 5, 2026", "Card payment", "10.00 RON", "", "90.00 RON"),
        (40.0, 300.0, "Account transactions from Jan 1, 2026 to Mar 31, 2026"),
        (_DATE, 320.0, "Date"),
        (_TEXT, 320.0, "Description"),
        (_OUT, 320.0, "Money out"),
        (_IN, 320.0, "Money in"),
        (_BALANCE, 320.0, "Balance"),
        *_payment(340.0, "Jan 6, 2026", "Card payment", "1,000.00 RON", "", "4,000.00 RON"),
    ]

    assert len(parse_statement(positioned_pdf([page]), layout=_layout()).rows) == 2


def test_money_out_printed_with_a_sign_still_goes_out() -> None:
    # The column says the direction: a bank that prints "-10.00" under Money out means 10 out.
    page = [
        *_head("RON"),
        *_payment(160.0, "Jan 5, 2026", "Card payment", "-10.00 RON", "", "90.00 RON"),
        *_payment(185.0, "Jan 6, 2026", "Card payment", "-5.00 RON", "", "85.00 RON"),
    ]

    assert len(parse_statement(positioned_pdf([page]), layout=_layout()).rows) == 2


def test_reads_without_checking_when_the_layout_names_no_balance() -> None:
    statement = parse_statement(_statement(second_balance="1.00 RON"), layout=_layout(balance=None))

    assert len(statement.rows) == 5


def test_refuses_a_pdf_that_does_not_print_the_header() -> None:
    other = _layout(header=["Booking date", "Details", "Amount"], balance=None)

    with pytest.raises(NoTableError):
        parse_statement(_statement(), layout=other)


# --- The layout itself ---


@pytest.mark.parametrize(
    "changes",
    [
        {"currency_title": "Statement"},
        {"currency_title": "{currency} Statement", "currency_column": None},
        {"header": ["Date"]},
        {"header": ["Date", "   "]},
        {"table_ends": [" "]},
        {"key": "Not a key"},
        {"bank": "not a bic"},
        {"masthead_ends": []},
        {"balance": {**_LAYOUT["balance"], "balance": "Closing"}},  # type: ignore[dict-item]
        {"unknown": True},
    ],
)
def test_refuses_a_layout_that_does_not_describe_a_table(changes: dict[str, object]) -> None:
    with pytest.raises(ValidationError):
        _layout(**changes)


# --- Over HTTP ---


@pytest.fixture
def auth_headers(monkeypatch: pytest.MonkeyPatch) -> dict[str, str]:
    monkeypatch.setenv("INTERNAL_SERVICE_AUTH_TOKEN", _TOKEN)

    return {"Authorization": f"Bearer {_TOKEN}"}


def _post(
    client: TestClient, headers: dict[str, str], action: str, content: bytes, data: dict[str, str]
):
    return client.post(
        f"/v1/statements/{action}",
        headers=headers,
        files={"file": ("statement.pdf", content, "application/octet-stream")},
        data=data,
    )


def test_check_answers_which_known_layout_a_pdf_is_printed_in(
    client: TestClient, auth_headers: dict[str, str]
) -> None:
    response = _post(
        client, auth_headers, "check", _statement(), {"layouts": json.dumps([_LAYOUT])}
    )

    assert response.status_code == 200
    assert response.json() == {"format": "PDF", "layout": "printed"}


def test_parse_reads_a_pdf_by_the_layout_it_is_given(
    client: TestClient, auth_headers: dict[str, str]
) -> None:
    response = _post(client, auth_headers, "parse", _statement(), {"layout": json.dumps(_LAYOUT)})

    assert response.status_code == 200
    assert response.json()["rows"][0] == [
        "Jan 5, 2026",
        "Card payment",
        "10.00 RON",
        "",
        "90.00 RON",
        "RON",
    ]
    assert response.json()["holder"] == "Example Holder"


def test_a_balance_that_does_not_add_up_is_refused_with_its_code(
    client: TestClient, auth_headers: dict[str, str]
) -> None:
    response = _post(
        client,
        auth_headers,
        "parse",
        _statement(second_balance="1.00 RON"),
        {"layout": json.dumps(_LAYOUT)},
    )

    assert response.status_code == 422
    assert response.json()["error"] == "BALANCE_MISMATCH"


def test_a_check_asked_to_look_for_too_many_layouts_is_refused(
    client: TestClient, auth_headers: dict[str, str]
) -> None:
    many = [{**_LAYOUT, "key": f"printed_{index}"} for index in range(51)]

    response = _post(client, auth_headers, "check", _statement(), {"layouts": json.dumps(many)})

    assert response.status_code == 422
    assert response.json()["error"] == "INVALID_LAYOUT"


@pytest.mark.parametrize(("action", "field"), [("check", "layouts"), ("parse", "layout")])
def test_a_layout_that_is_not_one_is_refused_and_nothing_is_read(
    client: TestClient, auth_headers: dict[str, str], action: str, field: str
) -> None:
    response = _post(client, auth_headers, action, _statement(), {field: '{"key": "x"'})

    assert response.status_code == 422
    assert response.json()["error"] == "INVALID_LAYOUT"
