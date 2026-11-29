"""Settings for the payee-cleaning endpoint.

Every value is an engineering threshold, not a fiscal one, and each is overridable through a
`PAYEE_*` environment variable rather than written at the call site (`docs/CODE-QUALITY.md` §4). The
names arrive from outside, so the request size is capped the way the statement reader's is.
"""

from pydantic import Field
from pydantic_settings import BaseSettings, SettingsConfigDict


class PayeeSettings(BaseSettings):
    """Loaded from `PAYEE_*`; every field has a safe default so the service runs unconfigured in
    development."""

    model_config = SettingsConfigDict(env_prefix="PAYEE_", extra="forbid", frozen=True)

    rules_path: str | None = Field(
        default=None,
        description="Path to the canonicalisation rules JSON. Unset uses the file shipped beside "
        "the module; point it at an editable copy to change the rules without a redeploy — the "
        "file is re-read when it changes on disk.",
    )
    max_names: int = Field(
        default=20_000,
        gt=0,
        description="Most payee names one request may carry. A personal account's year is a few "
        "thousand rows; beyond this the caller is not one statement import.",
    )
    max_name_length: int = Field(
        default=512,
        gt=0,
        description="A payee name is a short statement field; a longer string is truncated before "
        "the regexes see it, so a pathological input cannot make them slow.",
    )
    max_request_bytes: int = Field(
        default=16 * 1024 * 1024,
        gt=0,
        description="Largest request body accepted, by its declared Content-Length, refused before "
        "it is read into memory. A full `max_names` request of `max_name_length` names fits well "
        "inside this; a body beyond it is not one statement import.",
    )
