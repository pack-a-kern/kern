"""The contract ``POST /v1/payees/clean`` answers with.

The caller sends payee names and nothing else — no amount, no date, no account — and gets each name
back cleaned and typed. ``raw`` is echoed unchanged so the caller can map a result to its own row
without having to send anything that identifies the row.
"""

from pydantic import BaseModel, ConfigDict, Field

# Hard parse-time ceilings that bound how much a single request can make the endpoint hold, no
# matter the tunable PAYEE_* limits in config.py. They sit well above any real statement — one name
# is a short field and one import a few thousand rows — so they never reject a genuine call; they
# only refuse an input that could not be a statement import at all. The Content-Length guard on the
# route is the layer that keeps an oversized body out of memory before it is even parsed into these.
_MAX_NAME_LENGTH = 4096
_MAX_NAMES = 50_000


class PayeeName(BaseModel):
    """One payee name to clean, with how many rows carry it."""

    model_config = ConfigDict(frozen=True, extra="forbid")

    name: str = Field(
        max_length=_MAX_NAME_LENGTH,
        description="The raw counterparty text, exactly as the statement holds it.",
    )
    count: int = Field(
        default=1, ge=1, description="Rows carrying this name, used to rank person spellings."
    )


class CleanPayeesRequest(BaseModel):
    """The distinct payee names of one import, one entry each."""

    model_config = ConfigDict(frozen=True, extra="forbid")

    names: list[PayeeName] = Field(max_length=_MAX_NAMES)


class CleanedPayee(BaseModel):
    """One name, cleaned and typed."""

    model_config = ConfigDict(frozen=True, extra="forbid")

    raw: str = Field(description="The input name, unchanged, so the caller can map it back.")
    clean: str = Field(description="The canonical name, or empty for an empty input.")
    type: str = Field(description="merchant, company, person, other, or empty for an empty input.")


class CleanPayeesResponse(BaseModel):
    """Every input name, in the order it was given."""

    model_config = ConfigDict(frozen=True, extra="forbid")

    results: list[CleanedPayee]
