"""Reading a statement file in a disposable process — see `processing.isolation`.

The readers in `processing.statements.parse` are called through here and nowhere else in the
service. They used to run in the service's own process, where a workbook that unpacked to gigabytes
of empty rows could exhaust its memory and stop document reading and statement import for every
taxpayer at once. A file that runs out of memory or time now fails alone, refused as too large —
the remedy a person has is the same either way: export a smaller file.
"""

from processing.isolation import IsolatedTimeoutError, IsolatedWorkerDiedError, run_isolated
from processing.statements._worker import read_worker
from processing.statements.config import StatementParseSettings
from processing.statements.errors import FileTooLargeError, StatementParseError
from processing.statements.layout import StatementLayout
from processing.statements.parse import Grid, ParsedStatement, StatementCheck

_TOO_LARGE = "The file is too large to read."


def parse_statement_isolated(
    content: bytes,
    sheet: str | None,
    settings: StatementParseSettings,
    layout: StatementLayout | None = None,
) -> ParsedStatement:
    """`parse_statement`, in its own process."""
    result = _read("parse", content, sheet, settings, (layout,) if layout else ())

    if not isinstance(result, ParsedStatement):
        raise StatementParseError(f"worker returned an unexpected result: {type(result).__name__}")

    return result


def read_grid_isolated(content: bytes, sheet: str | None, settings: StatementParseSettings) -> Grid:
    """`read_grid`, in its own process."""
    result = _read("grid", content, sheet, settings, ())

    if not isinstance(result, Grid):
        raise StatementParseError(f"worker returned an unexpected result: {type(result).__name__}")

    return result


def check_statement_isolated(
    content: bytes, settings: StatementParseSettings, layouts: list[StatementLayout] | None = None
) -> StatementCheck:
    """`check_statement`, in its own process."""
    result = _read("check", content, None, settings, tuple(layouts or ()))

    if not isinstance(result, StatementCheck):
        raise StatementParseError(f"worker returned an unexpected result: {type(result).__name__}")

    return result


def _read(
    operation: str,
    content: bytes,
    sheet: str | None,
    settings: StatementParseSettings,
    layouts: tuple[StatementLayout, ...],
) -> object:
    try:
        status, payload = run_isolated(
            read_worker,
            (operation, content, sheet, layouts, settings),
            timeout_seconds=settings.parse_timeout_seconds,
        )
    except (IsolatedTimeoutError, IsolatedWorkerDiedError) as exc:
        raise FileTooLargeError(_TOO_LARGE) from exc

    if status == "ok":
        return payload
    if status == "refused" and isinstance(payload, StatementParseError):
        raise payload
    if status == "too_large":
        raise FileTooLargeError(_TOO_LARGE)

    raise StatementParseError(f"unexpected reader failure: status={status!r}")
