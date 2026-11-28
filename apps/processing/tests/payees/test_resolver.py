"""`resolve` — person clustering, with placeholder names."""

from processing.payees.resolver import person_stop_words, resolve

_STOP = person_stop_words(frozenset())


def test_reversed_order_is_one_person() -> None:
    mapping = resolve({"Popescu Ion": 1, "Ion Popescu": 1}, _STOP)
    assert len(set(mapping.values())) == 1


def test_the_fuller_spelling_wins_as_the_canonical_name() -> None:
    mapping = resolve({"Popescu Ion Vasile": 2, "Popescu Ion": 1}, _STOP)
    assert set(mapping.values()) == {"Popescu Ion Vasile"}


def test_only_one_shared_token_stays_separate() -> None:
    mapping = resolve({"Popescu Ion": 1, "Ionescu Maria": 1}, _STOP)
    assert len(set(mapping.values())) == 2


def test_a_single_letter_initial_does_not_count_toward_the_match() -> None:
    mapping = resolve({"Popescu I Vasile": 1, "Vasile Popescu": 1}, _STOP)
    assert len(set(mapping.values())) == 1


def test_business_tokens_keep_two_parties_from_merging_on_them() -> None:
    names = {"Alpha Trading Group": 1, "Beta Trading Group": 1}
    # Unstopped, the two share 'trading' and 'group' and wrongly collapse into one.
    assert len(set(resolve(names, person_stop_words(frozenset())).values())) == 1
    kept_apart = resolve(names, person_stop_words(frozenset({"trading", "group"})))
    assert len(set(kept_apart.values())) == 2
