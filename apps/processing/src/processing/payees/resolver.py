"""Group the person payees that are the same real person under one name.

Two person names are the same person when they share at least two name tokens, order-independent and
ignoring case and diacritics ('Ion Popescu' == 'Popescu Ion'; 'Popescu Ion Vasile' == 'Popescu
Ion'). Single-letter initials and generic business or location words do not count toward the two.
Matches link transitively, so spelling variants collapse into one cluster, and each cluster's name
is the most complete spelling, then the most frequent, then the longest. Resolution is over the
names handed in — one import's rows — and nothing else: it never reaches for the database.
"""

from __future__ import annotations

import re
import unicodedata
from collections import Counter, defaultdict

_MIN_SHARED = 2
_SEPARATOR = re.compile(r"[\s\-]+")

# A token carried by more than this many names tells no two of them apart — it is effectively a stop
# word the rules missed (an over-common surname, a word that slipped the business list). Skipping it
# in the co-occurrence pass bounds that pass to O(names x tokens x this) instead of O(names^2) when
# one token is shared by nearly everyone, and costs real data nothing: a pair that is the same
# person still shares a second, discriminating token, and two shared tokens are what a match needs.
_MAX_TOKEN_FANOUT = 512

# Generic words that are never part of a real personal name, so two unrelated parties are not merged
# on a shared mall, legal form or payment word. Combined with the rules' own business tokens.
_EXTRA_STOP = frozenset(
    {
        "gmbh",
        "ltd",
        "bv",
        "llc",
        "inc",
        "oy",
        "nv",
        "spa",
        "plc",
        "kft",
        "payments",
        "payment",
        "plus",
        "premium",
        "subscr",
        "bill",
        "mall",
        "plaza",
        "sun",
        "afi",
        "vitan",
        "pallady",
        "baneasa",
        "cotroceni",
        "shopping",
        "shoppingcity",
        "center",
        "centru",
        "park",
        "city",
        "store",
        "market",
        "auto",
        "wash",
        "inmedio",
        "inm",
        "romania",
        "bucuresti",
        "sa",
    }
)


def person_stop_words(business_tokens: frozenset[str]) -> frozenset[str]:
    """The words that do not count toward a two-name match: the rules' business tokens plus the
    generic legal and location words above."""
    return business_tokens | _EXTRA_STOP


def _fold(value: str) -> str:
    """Lower-case and strip diacritics (ă/â/î/ș/ț -> a/a/i/s/t)."""
    folded = unicodedata.normalize("NFKD", value or "")
    return "".join(ch for ch in folded if not unicodedata.combining(ch)).lower()


def _name_tokens(name: str, stop: frozenset[str]) -> frozenset[str]:
    """The tokens used for matching: folded, alphabetic, length >= 2, with initials and generic
    words removed."""
    parts = _SEPARATOR.split(_fold(name).strip())
    return frozenset(
        part for part in parts if len(part) >= 2 and part.isalpha() and part not in stop
    )


class _UnionFind:
    """Disjoint-set over names, so a chain of pairwise matches collapses into one cluster."""

    def __init__(self) -> None:
        self.parent: dict[str, str] = {}

    def find(self, item: str) -> str:
        self.parent.setdefault(item, item)
        root = item
        while self.parent[root] != root:
            root = self.parent[root]
        while self.parent[item] != root:  # path compression
            self.parent[item], item = root, self.parent[item]
        return root

    def union(self, left: str, right: str) -> None:
        root_left, root_right = self.find(left), self.find(right)
        if root_left != root_right:
            self.parent[root_left] = root_right


def resolve(counts: dict[str, int], stop: frozenset[str]) -> dict[str, str]:
    """``{name: canonical_name}`` for the person names in ``counts`` (name -> how often it appears).
    A name that matches nothing maps to itself."""
    names = list(counts)
    tokens = {name: _name_tokens(name, stop) for name in names}

    index: dict[str, list[str]] = defaultdict(list)
    for name in names:
        for token in tokens[name]:
            index[token].append(name)

    union_find = _UnionFind()
    for name in names:
        union_find.find(name)  # register even a name that clusters with nobody.
        shared: Counter[str] = Counter()
        for token in tokens[name]:
            bucket = index[token]
            if len(bucket) > _MAX_TOKEN_FANOUT:
                continue
            for other in bucket:
                if other != name:
                    shared[other] += 1
        for other, count in shared.items():
            if count >= _MIN_SHARED:
                union_find.union(name, other)

    groups: dict[str, list[str]] = defaultdict(list)
    for name in names:
        groups[union_find.find(name)].append(name)

    mapping: dict[str, str] = {}
    for members in groups.values():
        canonical = max(
            members, key=lambda name: (len(tokens[name]), counts[name], len(name), name)
        )
        for name in members:
            mapping[name] = canonical
    return mapping
