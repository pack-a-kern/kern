"""`canonicalise` — each stage, against synthetic rules."""

from processing.payees.pipeline import canonicalise
from processing.payees.rules import CompiledRules


def test_strips_a_location_tail_then_matches_a_brand(compiled: CompiledRules) -> None:
    assert canonicalise("TESTMART 0033 BRANCH  RO  CITY", compiled) == ("Testmart", "merchant")


def test_peels_a_processor_wrapper_then_matches(compiled: CompiledRules) -> None:
    assert canonicalise("TESTPAY *FUELCO STATION  RO  CITY", compiled) == ("Fuelco", "merchant")


def test_keeps_a_prefix_label_with_its_remainder(compiled: CompiledRules) -> None:
    assert canonicalise("SEARCHCO *MAPS  RO  CITY", compiled) == ("SearchCo - Maps", "merchant")


def test_tags_a_company_by_its_suffix(compiled: CompiledRules) -> None:
    assert canonicalise("EXAMPLE TRADING SRL  RO  CITY", compiled) == (
        "Example Trading Srl",
        "company",
    )


def test_tags_a_plain_two_word_name_as_a_person(compiled: CompiledRules) -> None:
    assert canonicalise("Popescu Ion", compiled) == ("Popescu Ion", "person")


def test_a_name_carrying_a_national_id_is_other_not_person(compiled: CompiledRules) -> None:
    assert canonicalise("Public Office/1850127460085", compiled) == ("Public Office", "other")


def test_a_location_row_with_no_brand_rule_is_still_a_merchant(compiled: CompiledRules) -> None:
    assert canonicalise("UNKNOWN SHOP 12  RO  CITY", compiled) == ("Unknown Shop 12", "merchant")


def test_an_empty_name_stays_empty(compiled: CompiledRules) -> None:
    assert canonicalise("   ", compiled) == ("", "")
