"""The rules load from the shipped default and re-read when the file changes."""

import json
import os
from pathlib import Path
from typing import Any

import pytest

from processing.payees.pipeline import canonicalise
from processing.payees.rules import current_rules

_BASE: dict[str, Any] = {
    "country_codes": ["RO"],
    "company_suffix_re": r"(?:^|\s)srl\.?$",
    "processor_prefix_re": r"^pp\s*\*\s*",
    "cnp_strip_re": r"\s*/\s*\d{13}\b",
    "business_tokens": [],
    "prefix_labels": {},
    "canonical_rules": [{"name": "Alpha", "starts": ["acme"], "contains": [], "regex": []}],
}


def test_the_shipped_default_rules_compile_and_type_a_person(
    monkeypatch: pytest.MonkeyPatch,
) -> None:
    monkeypatch.delenv("PAYEE_RULES_PATH", raising=False)
    rules = current_rules()
    assert rules.canonical  # the shipped file carries brand rules
    assert canonicalise("Popescu Ion", rules) == ("Popescu Ion", "person")


def test_editing_the_rules_file_takes_effect_without_a_restart(
    tmp_path: Path, monkeypatch: pytest.MonkeyPatch
) -> None:
    path = tmp_path / "rules.json"
    path.write_text(json.dumps(_BASE), encoding="utf-8")
    monkeypatch.setenv("PAYEE_RULES_PATH", str(path))

    assert canonicalise("ACME SHOP  RO  CITY", current_rules()) == ("Alpha", "merchant")

    edited = {
        **_BASE,
        "canonical_rules": [{"name": "Beta", "starts": ["acme"], "contains": [], "regex": []}],
    }
    path.write_text(json.dumps(edited), encoding="utf-8")
    # Force a later mtime so the change is seen even where the filesystem's timestamp is coarse.
    future = os.path.getmtime(path) + 10
    os.utime(path, (future, future))

    assert canonicalise("ACME SHOP  RO  CITY", current_rules()) == ("Beta", "merchant")
