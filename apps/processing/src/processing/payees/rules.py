"""Loading and compiling the payee-canonicalisation rules.

The rules are data, not code: a merchant, a country code or a legal suffix can be added by editing a
JSON file, with no code change and no redeploy. The file is read from ``PAYEE_RULES_PATH`` when set,
otherwise the copy shipped beside this module, and it is re-read when it changes on disk — by
modification time, so an edit is live on the next request while an unchanged file is compiled once
and reused.
"""

from __future__ import annotations

import json
import os
import re
import threading
from dataclasses import dataclass
from typing import Any

from processing.payees.config import PayeeSettings

_DEFAULT_RULES_PATH = os.path.join(
    os.path.dirname(os.path.abspath(__file__)), "payee_rules.default.json"
)


@dataclass(frozen=True)
class CanonicalRule:
    """One brand rule: a canonical ``name`` and the three ways a raw payee can match it. A rule
    matches when any of its ``starts``/``contains``/``regex`` hit (case-insensitive)."""

    name: str
    starts: tuple[str, ...]
    contains: tuple[str, ...]
    regex: tuple[re.Pattern[str], ...]


@dataclass(frozen=True)
class CompiledRules:
    """The rules file compiled once into the patterns the pipeline runs."""

    tail: re.Pattern[str]
    company: re.Pattern[str]
    business_tokens: frozenset[str]
    processor: re.Pattern[str]
    cnp: re.Pattern[str]
    prefix_labels: tuple[tuple[re.Pattern[str], str], ...]
    canonical: tuple[CanonicalRule, ...]


def compile_rules(cfg: dict[str, Any]) -> CompiledRules:
    codes = sorted({str(c).upper() for c in cfg["country_codes"]}, key=len, reverse=True)
    tail = re.compile(r"\s{2,}(?:" + "|".join(codes) + r")(?:\s{2,}|\s*-\s*)\S.*$", re.IGNORECASE)
    prefix = tuple(
        (re.compile(r"^" + re.escape(str(key)) + r"\s*\*\s*(.+)$", re.IGNORECASE), str(value))
        for key, value in dict(cfg.get("prefix_labels", {})).items()
    )
    canonical = tuple(
        CanonicalRule(
            name=str(rule.get("name", "")),
            starts=tuple(str(s).lower() for s in rule.get("starts", [])),
            contains=tuple(str(s).lower() for s in rule.get("contains", [])),
            regex=tuple(re.compile(str(p), re.IGNORECASE) for p in rule.get("regex", [])),
        )
        for rule in cfg["canonical_rules"]
    )

    return CompiledRules(
        tail=tail,
        company=re.compile(str(cfg["company_suffix_re"]), re.IGNORECASE),
        business_tokens=frozenset(str(t).lower() for t in cfg["business_tokens"]),
        processor=re.compile(str(cfg["processor_prefix_re"]), re.IGNORECASE),
        cnp=re.compile(str(cfg["cnp_strip_re"])),
        prefix_labels=prefix,
        canonical=canonical,
    )


_lock = threading.Lock()
_cache: dict[str, tuple[float, CompiledRules]] = {}


def current_rules() -> CompiledRules:
    """The compiled rules, re-read when the file changes.

    Cached by path and modification time: an unchanged file is compiled once, and an edit is picked
    up on the next request. The compile happens outside the lock so a reload never blocks every
    in-flight request; two concurrent reloads at most compile twice, which is harmless.
    """
    path = PayeeSettings().rules_path or _DEFAULT_RULES_PATH
    mtime = os.path.getmtime(path)

    with _lock:
        cached = _cache.get(path)
        if cached is not None and cached[0] == mtime:
            return cached[1]

    with open(path, encoding="utf-8") as handle:
        compiled = compile_rules(json.load(handle))

    with _lock:
        _cache[path] = (mtime, compiled)

    return compiled
