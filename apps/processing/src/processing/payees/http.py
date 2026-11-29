"""``POST /v1/payees/clean`` — a statement's payee names, canonicalised and person-unified.

Called by Laravel's statement import over the internal network, authenticated with the same shared
secret as the other endpoints. It is given names and nothing else — no amount, no date, no account —
and says nothing about them in any log line. The work is pure string rules, so it runs in a thread
rather than an isolated worker process, and the request size is capped so a caller cannot make it
slow.
"""

import logging
from collections import Counter

from fastapi import APIRouter, Depends, HTTPException, Request
from fastapi.responses import JSONResponse
from starlette.concurrency import run_in_threadpool

from processing.documents.http_schemas import ErrorResponse
from processing.internal_auth import require_internal_auth
from processing.payees.config import PayeeSettings
from processing.payees.pipeline import canonicalise
from processing.payees.resolver import person_stop_words, resolve
from processing.payees.rules import current_rules
from processing.payees.schemas import (
    CleanedPayee,
    CleanPayeesRequest,
    CleanPayeesResponse,
    PayeeName,
)

logger = logging.getLogger("processing.payees.http")

router = APIRouter()


def _enforce_request_size(request: Request) -> None:
    """Refuse an oversized body on its declared Content-Length, before it is read into memory.

    Runs as a dependency, so it fires before the request body is parsed into ``CleanPayeesRequest``:
    a caller that declares more than ``max_request_bytes`` is turned away without the names ever
    being materialised, where the ``max_names`` check below can only run once they already are. A
    request without a Content-Length is left to the schema's count and length caps.
    """
    settings = PayeeSettings()
    declared = request.headers.get("content-length")
    if declared is not None and declared.isdigit() and int(declared) > settings.max_request_bytes:
        logger.info("payees.clean.body_too_large", extra={"event": "payees.clean.body_too_large"})
        raise HTTPException(
            status_code=413,
            detail={"error": "BODY_TOO_LARGE", "message": "Request body too large."},
        )


def _clean(names: list[PayeeName], max_length: int) -> list[CleanedPayee]:
    rules = current_rules()
    stop = person_stop_words(rules.business_tokens)

    canonical: list[tuple[str, str, str]] = []
    person_counts: Counter[str] = Counter()
    for item in names:
        clean, kind = canonicalise(item.name[:max_length], rules)
        canonical.append((item.name, clean, kind))
        if kind == "person" and clean:
            person_counts[clean] += item.count

    people = resolve(dict(person_counts), stop) if person_counts else {}

    return [
        CleanedPayee(
            raw=raw,
            clean=people.get(clean, clean) if kind == "person" else clean,
            type=kind,
        )
        for raw, clean, kind in canonical
    ]


@router.post(
    "/v1/payees/clean",
    response_model=CleanPayeesResponse,
    responses={
        401: {"model": ErrorResponse},
        413: {"model": ErrorResponse},
    },
)
async def clean_payees(
    request: CleanPayeesRequest,
    _size: None = Depends(_enforce_request_size),
    _auth: None = Depends(require_internal_auth),
) -> CleanPayeesResponse | JSONResponse:
    settings = PayeeSettings()

    if len(request.names) > settings.max_names:
        logger.info("payees.clean.too_many", extra={"event": "payees.clean.too_many"})
        return JSONResponse(
            status_code=413,
            content=ErrorResponse(
                error="TOO_MANY_NAMES",
                message="Too many payee names in one request.",
            ).model_dump(),
        )

    results = await run_in_threadpool(_clean, request.names, settings.max_name_length)

    return CleanPayeesResponse(results=results)
