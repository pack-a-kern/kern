"""The contract ``POST /v1/payees/clean`` answers with.

The caller sends payee names and nothing else — no amount, no date, no account — and gets each name
back cleaned and typed. ``raw`` is echoed unchanged so the caller can map a result to its own row
without having to send anything that identifies the row.
"""

from pydantic import BaseModel, ConfigDict, Field


class PayeeName(BaseModel):
    """One payee name to clean, with how many rows carry it."""

    model_config = ConfigDict(frozen=True, extra="forbid")

    name: str = Field(description="The raw counterparty text, exactly as the statement holds it.")
    count: int = Field(
        default=1, ge=1, description="Rows carrying this name, used to rank person spellings."
    )


class CleanPayeesRequest(BaseModel):
    """The distinct payee names of one import, one entry each."""

    model_config = ConfigDict(frozen=True, extra="forbid")

    names: list[PayeeName]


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
