"""Canonicalise one payee name: clean it and tag what kind of party it is.

The data lives in the rules file; only the stage order is here:

  1. strip a trailing ``  <COUNTRY>  <city>`` location tail for a known country code;
  2. strip an embedded ``/<13-digit CNP>`` (a national ID) — a payee that carried one is an
     official/bill payee, never a person;
  3. peel payment-processor wrappers (``<PROCESSOR> * merchant``) so the merchant underneath shows;
  4. apply the ordered brand rules (first match wins) into a canonical merchant name;
  5. a company suffix (SRL/SA/PFA/...) gives ``company``; a two-to-four-word personal name gives
     ``person``; anything else gives ``other``.

    canonicalise("RETAILER 0033 BRANCH  RO  CITY", rules) -> ("Retailer", "merchant")
    canonicalise("EXAMPLE TRADING SRL  RO  CITY", rules) -> ("Example Trading Srl", "company")
    canonicalise("Popescu Ion", rules)                    -> ("Popescu Ion", "person")
"""

from __future__ import annotations

import re

from processing.payees.rules import CanonicalRule, CompiledRules

# A human name is letters and simple separators only; symbols, digits and domains belong to
# merchants and processors, so their presence rules a name out of being a person.
_HAS_SYMBOL = re.compile(r"[*/@+&\d]")
_HAS_DOMAIN = re.compile(r"\.(?:ro|eu|com|net|org|io)\b", re.IGNORECASE)
_WORD = re.compile(r"[^\W\d_]+(?:[-'][^\W\d_]+)*", re.UNICODE)
_LETTERS = re.compile(r"[^\W\d_]+", re.UNICODE)
_DANGLING = re.compile(r"^[\s*,\-]+|[\s*,\-]+$")
_WHITESPACE = re.compile(r"\s+")


def _titlecase(value: str) -> str:
    """One standard shape for a clean name: first letter of each word up, the rest down, so
    'WOLT ROMANIA' and 'taxify' become 'Wolt Romania' and 'Taxify'."""
    return _LETTERS.sub(
        lambda match: match.group(0)[:1].upper() + match.group(0)[1:].lower(), value
    )


def _final(name: str) -> str:
    """Collapse inner whitespace and drop a dangling '-', '*' or ',' at either end. Trailing dots
    are kept, so 'S.R.L.' and '.com' names survive."""
    return _DANGLING.sub("", _WHITESPACE.sub(" ", name).strip())


def _strip_tail(value: str, rules: CompiledRules) -> tuple[str, bool]:
    """Remove a trailing '  CC  city' / '  CC-city' location for a known country code. A location
    tail appears on card/merchant rows, never on a person-to-person transfer, so finding one is a
    strong 'this is a merchant' signal."""
    stripped = rules.tail.sub("", value)
    return _WHITESPACE.sub(" ", stripped).strip(), stripped != value


def _strip_cnp(value: str, rules: CompiledRules) -> tuple[str, bool]:
    """Remove an embedded '/<13-digit CNP>'. A payee that carried a national ID is an official or
    bill payee, tagged 'other', never a person."""
    new = _WHITESPACE.sub(" ", rules.cnp.sub("", value)).strip(" /-")
    return (new, True) if new and new != value else (value, False)


def _strip_processor(core: str, rules: CompiledRules) -> tuple[str, bool]:
    """Peel payment-processor wrappers, repeatedly, so the real merchant underneath can meet the
    brand rules."""
    wrapped = False
    while True:
        new = rules.processor.sub("", core, count=1).strip()
        if new and new != core:
            core, wrapped = new, True
        else:
            return core, wrapped


def _clean_remainder(value: str) -> str:
    """A processor remainder kept as the bank wrote it — domain and casing preserved; only
    surrounding punctuation and whitespace are trimmed."""
    return _WHITESPACE.sub(" ", value.strip(" *")).strip(" *")


def _matches(rule: CanonicalRule, core: str, low: str) -> bool:
    if any(low.startswith(prefix) for prefix in rule.starts):
        return True
    if any(token in low for token in rule.contains):
        return True
    return any(pattern.search(core) for pattern in rule.regex)


def _is_person(core: str, rules: CompiledRules) -> bool:
    if _HAS_SYMBOL.search(core) or _HAS_DOMAIN.search(core):
        return False
    words = _WORD.findall(core)
    if not 2 <= len(words) <= 4:
        return False
    return not any(word in rules.business_tokens for word in core.lower().split())


def canonicalise(raw: str, rules: CompiledRules) -> tuple[str, str]:
    """``(clean_name, type)`` where type is ``merchant``/``company``/``person``/``other``, or
    ``("", "")`` for an empty payee. Nothing is hard-coded beyond the stage order; the rest is
    rules."""
    raw = (raw or "").strip()
    if not raw:
        return "", ""

    raw = raw.replace("_", " ")  # '_' is a word char, so it hides a word boundary from the rules.
    core, had_tail = _strip_tail(raw, rules)
    core, had_cnp = _strip_cnp(core, rules)

    for pattern, label in rules.prefix_labels:
        match = pattern.match(core)
        if match:
            rest = _final(_titlecase(_WHITESPACE.sub(" ", match.group(1)).strip(" *")))
            return (_final(f"{label} - {rest}") if rest else label), "merchant"

    core, wrapped = _strip_processor(core, rules)
    low = core.lower()
    for rule in rules.canonical:
        if _matches(rule, core, low):
            return _final(rule.name), "merchant"

    if rules.company.search(core):
        name, kind = _titlecase(core), "company"
    elif wrapped:  # a processor payment to a brand with no rule: keep the remainder verbatim.
        name, kind = _clean_remainder(core), "merchant"
    elif had_tail:  # a POS location tail but no brand rule: a merchant all the same.
        name, kind = _titlecase(core), "merchant"
    elif had_cnp:  # carried a national ID: an official/bill payee, not a person.
        name, kind = _titlecase(core), "other"
    elif _is_person(core, rules):  # only names with no tail reach here.
        name, kind = _titlecase(core), "person"
    else:
        name, kind = _titlecase(core), "other"

    name = _final(name)
    return (name, kind) if name else ("", "")
