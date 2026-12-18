"""`POST /v1/statements/parse` — a bank statement file, read into rows — `/check`, the same
refusals without the reading, and `POST /v1/spreadsheets/grid`, a workbook's sheet as plain rows
for a caller that knows its layout.

Called by Laravel's statement import over the internal network, authenticated with the same shared
secret as the document endpoints. Like them, it maps each refusal to a closed code the screen can
translate, and says nothing about the content of the file in any log line.
"""

import logging
from typing import Annotated

from fastapi import APIRouter, Depends, File, Form, UploadFile
from fastapi.responses import JSONResponse
from pydantic import TypeAdapter, ValidationError
from starlette.concurrency import run_in_threadpool

from processing.documents.http_schemas import ErrorResponse
from processing.internal_auth import require_internal_auth
from processing.statements.config import StatementParseSettings
from processing.statements.errors import (
    BalanceMismatchError,
    EncryptedFileError,
    FileTooLargeError,
    NoTableError,
    NoTextLayerError,
    StatementParseError,
    TooManyPagesError,
    TooManyRowsError,
    UnsupportedFormatError,
)
from processing.statements.isolated import (
    check_statement_isolated,
    parse_statement_isolated,
    read_grid_isolated,
)
from processing.statements.layout import StatementLayout
from processing.statements.parse import describe_columns
from processing.statements.schemas import (
    CheckStatementResponse,
    ColumnPayload,
    GridResponse,
    ParseStatementResponse,
)

logger = logging.getLogger("processing.statements.http")

router = APIRouter()

# One entry per refusal a person can act on. A new subclass without an entry falls through to the
# generic 422 — deliberate, so a missing entry degrades rather than crashes.
_ERROR_STATUS: dict[type[StatementParseError], tuple[int, str]] = {
    FileTooLargeError: (413, "TOO_LARGE"),
    UnsupportedFormatError: (422, "UNSUPPORTED_FORMAT"),
    EncryptedFileError: (422, "ENCRYPTED_FILE"),
    NoTextLayerError: (422, "NO_TEXT_LAYER"),
    NoTableError: (422, "NO_TABLE"),
    TooManyRowsError: (422, "TOO_MANY_ROWS"),
    TooManyPagesError: (422, "TOO_MANY_PAGES"),
    BalanceMismatchError: (422, "BALANCE_MISMATCH"),
}
_UNKNOWN_ERROR_STATUS = (422, "PARSE_FAILED")

_LAYOUTS = TypeAdapter(list[StatementLayout])
_LAYOUT = TypeAdapter(StatementLayout)


def _invalid_layout(event: str) -> JSONResponse:
    """The caller's own configuration did not describe a layout: a fault to fix there, not here."""
    logger.warning(event, extra={"event": event, "error_code": "INVALID_LAYOUT"})

    return JSONResponse(
        status_code=422,
        content=ErrorResponse(
            error="INVALID_LAYOUT", message="The statement layout sent is not valid."
        ).model_dump(),
    )


def _refusal(exc: StatementParseError, event: str) -> JSONResponse:
    status_code, error_code = _ERROR_STATUS.get(type(exc), _UNKNOWN_ERROR_STATUS)
    logger.info(event, extra={"event": event, "error_code": error_code})

    return JSONResponse(
        status_code=status_code,
        content=ErrorResponse(error=error_code, message=str(exc)).model_dump(),
    )


@router.post(
    "/v1/statements/check",
    response_model=CheckStatementResponse,
    responses={
        401: {"model": ErrorResponse},
        413: {"model": ErrorResponse},
        422: {"model": ErrorResponse},
    },
)
async def check(
    file: Annotated[
        UploadFile,
        File(description="Raw statement bytes: CSV, XLSX, XLS or PDF. Only the bytes decide."),
    ],
    _authenticated: Annotated[None, Depends(require_internal_auth)],
    layouts: Annotated[
        str | None, Form(description="The known layouts to look for, as a JSON list.")
    ] = None,
) -> CheckStatementResponse | JSONResponse:
    """Whether the file could be read here, refused with the same codes `parse` would use — and
    which of the known layouts a PDF is printed in.

    Asked before a PDF is sent out to be converted: a scan, a password or too many pages is refused
    here and never leaves the installation, and neither does a PDF in a known layout.
    """
    content = await file.read()
    settings = StatementParseSettings()

    try:
        known = _LAYOUTS.validate_json(layouts) if layouts else []
    except ValidationError:
        return _invalid_layout("statement_check_invalid_layout")

    if len(known) > settings.max_layouts:
        return _invalid_layout("statement_check_too_many_layouts")

    try:
        checked = await run_in_threadpool(check_statement_isolated, content, settings, known)
    except StatementParseError as exc:
        return _refusal(exc, "statement_check_rejected")

    return CheckStatementResponse(format=checked.file_format, layout=checked.layout)


@router.post(
    "/v1/statements/parse",
    response_model=ParseStatementResponse,
    responses={
        401: {"model": ErrorResponse},
        413: {"model": ErrorResponse},
        422: {"model": ErrorResponse},
    },
)
async def parse(
    file: Annotated[
        UploadFile,
        File(description="Raw statement bytes: CSV, XLSX, XLS or PDF. Only the bytes decide."),
    ],
    _authenticated: Annotated[None, Depends(require_internal_auth)],
    sheet: Annotated[str | None, Form(description="Which sheet to read, for a workbook.")] = None,
    layout: Annotated[
        str | None,
        Form(description="The known layout `check` recognised, as JSON, to read a PDF by."),
    ] = None,
) -> ParseStatementResponse | JSONResponse:
    """Reads the file into rows and describes its columns.

    Read in a disposable process (`processing.statements.isolated`), so a file that unpacks to more
    than its memory allows fails alone; waited on from a thread, so the wait does not block every
    other request in the service.
    """
    content = await file.read()
    settings = StatementParseSettings()

    try:
        known = _LAYOUT.validate_json(layout) if layout else None
    except ValidationError:
        return _invalid_layout("statement_parse_invalid_layout")

    try:
        statement = await run_in_threadpool(
            parse_statement_isolated, content, sheet, settings, known
        )
    except StatementParseError as exc:
        return _refusal(exc, "statement_parse_rejected")

    columns = describe_columns(statement, settings)

    logger.info(
        "statement_parse_completed",
        extra={
            "event": "statement_parse_completed",
            # Counts and the format only: how many rows a person's statement has is operational,
            # what is in them is not.
            "file_format": statement.file_format,
            "row_count": len(statement.rows),
            "column_count": len(columns),
        },
    )

    return ParseStatementResponse(
        format=statement.file_format,
        sheet=statement.sheet,
        sheets=statement.sheets,
        header_row=statement.header_row,
        columns=[ColumnPayload.model_validate(column) for column in columns],
        rows=statement.rows,
        preamble=statement.preamble,
        holder=statement.holder,
        row_count=len(statement.rows),
        warnings=statement.warnings,
        labels_by_amount_column=statement.labels_by_amount_column,
    )


@router.post(
    "/v1/spreadsheets/grid",
    response_model=GridResponse,
    responses={
        401: {"model": ErrorResponse},
        413: {"model": ErrorResponse},
        422: {"model": ErrorResponse},
    },
)
async def grid(
    file: Annotated[UploadFile, File(description="Raw workbook bytes, XLSX. The bytes decide.")],
    _authenticated: Annotated[None, Depends(require_internal_auth)],
    sheet: Annotated[
        str | None, Form(description="Which sheet to read; the first if none.")
    ] = None,
) -> GridResponse | JSONResponse:
    """A workbook's sheet as rows of text cells, read with the statement reader's limits and in
    its disposable process, and interpreted not at all."""
    content = await file.read()

    try:
        read = await run_in_threadpool(read_grid_isolated, content, sheet, StatementParseSettings())
    except StatementParseError as exc:
        return _refusal(exc, "spreadsheet_grid_rejected")

    logger.info(
        "spreadsheet_grid_completed",
        extra={"event": "spreadsheet_grid_completed", "row_count": len(read.rows)},
    )

    return GridResponse(sheet=read.sheet, sheets=read.sheets, rows=read.rows)
