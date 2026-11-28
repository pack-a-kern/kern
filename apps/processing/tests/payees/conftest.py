"""Synthetic rules for the payee tests.

No real merchant or person data: the brands here are invented ('Testmart', 'Fuelco') and the names
are placeholders, so the tests prove the stage order and the clustering without carrying anyone's
actual payees.
"""

from typing import Any

import pytest

from processing.payees.rules import CompiledRules, compile_rules

SYNTHETIC_RULES: dict[str, Any] = {
    "country_codes": ["RO", "GR", "IE"],
    "company_suffix_re": r"(?:^|\s)(?:srl|s\.?r\.?l\.?|sa|s\.?a\.?|pfa)\.?$",
    "processor_prefix_re": r"^(?:(?:testpay|pp)\s*\*\s*)",
    "cnp_strip_re": r"\s*/\s*\d{13}\b",
    "business_tokens": ["store", "market"],
    "prefix_labels": {"searchco": "SearchCo"},
    "canonical_rules": [
        {"name": "Testmart", "starts": ["testmart"], "contains": [], "regex": []},
        {"name": "Fuelco", "starts": [], "contains": ["fuelco"], "regex": []},
    ],
}


@pytest.fixture
def compiled() -> CompiledRules:
    return compile_rules(SYNTHETIC_RULES)
