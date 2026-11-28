"""`POST /v1/payees/clean` — the endpoint Laravel's statement import calls.

Pointed at a synthetic rules file so the contract is asserted without any real payee in it.
"""

import json
from pathlib import Path
from typing import Any

import pytest
from fastapi.testclient import TestClient

_TOKEN = "test-shared-secret-token"

_RULES: dict[str, Any] = {
    "country_codes": ["RO"],
    "company_suffix_re": r"(?:^|\s)srl\.?$",
    "processor_prefix_re": r"^pp\s*\*\s*",
    "cnp_strip_re": r"\s*/\s*\d{13}\b",
    "business_tokens": [],
    "prefix_labels": {},
    "canonical_rules": [{"name": "Testmart", "starts": ["testmart"], "contains": [], "regex": []}],
}


@pytest.fixture(autouse=True)
def environment(monkeypatch: pytest.MonkeyPatch, tmp_path: Path) -> None:
    monkeypatch.setenv("INTERNAL_SERVICE_AUTH_TOKEN", _TOKEN)
    path = tmp_path / "rules.json"
    path.write_text(json.dumps(_RULES), encoding="utf-8")
    monkeypatch.setenv("PAYEE_RULES_PATH", str(path))


@pytest.fixture
def auth() -> dict[str, str]:
    return {"Authorization": f"Bearer {_TOKEN}"}


def test_refuses_an_unauthenticated_call(client: TestClient) -> None:
    assert client.post("/v1/payees/clean", json={"names": []}).status_code == 401


def test_cleans_and_types_each_name(client: TestClient, auth: dict[str, str]) -> None:
    response = client.post(
        "/v1/payees/clean",
        headers=auth,
        json={
            "names": [
                {"name": "TESTMART 0033 BRANCH  RO  CITY", "count": 3},
                {"name": "EXAMPLE TRADING SRL", "count": 1},
                {"name": "Popescu Ion", "count": 1},
                {"name": "", "count": 1},
            ]
        },
    )

    assert response.status_code == 200

    results = {row["raw"]: (row["clean"], row["type"]) for row in response.json()["results"]}
    assert results["TESTMART 0033 BRANCH  RO  CITY"] == ("Testmart", "merchant")
    assert results["EXAMPLE TRADING SRL"] == ("Example Trading Srl", "company")
    assert results["Popescu Ion"] == ("Popescu Ion", "person")
    assert results[""] == ("", "")


def test_unifies_person_spellings_within_the_request(
    client: TestClient, auth: dict[str, str]
) -> None:
    response = client.post(
        "/v1/payees/clean",
        headers=auth,
        json={
            "names": [
                {"name": "Popescu Ion Vasile", "count": 5},
                {"name": "Ion Popescu", "count": 1},
            ]
        },
    )

    assert response.status_code == 200
    assert {row["clean"] for row in response.json()["results"]} == {"Popescu Ion Vasile"}


def test_refuses_more_names_than_the_cap(
    client: TestClient, auth: dict[str, str], monkeypatch: pytest.MonkeyPatch
) -> None:
    monkeypatch.setenv("PAYEE_MAX_NAMES", "2")

    response = client.post(
        "/v1/payees/clean",
        headers=auth,
        json={"names": [{"name": "a"}, {"name": "b"}, {"name": "c"}]},
    )

    assert response.status_code == 413
    assert response.json()["error"] == "TOO_MANY_NAMES"
