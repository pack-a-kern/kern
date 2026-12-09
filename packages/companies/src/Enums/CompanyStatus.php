<?php

declare(strict_types=1);

namespace Kern\Companies\Enums;

/**
 * Where a company stands in its life, reduced from the words the several registers use to a short set the
 * record keeps. The source's own words are not thrown away — they are kept beside this on the row — but a
 * query ("the active companies", "those in insolvency") reads this.
 *
 * `unknown` is honest: a company read from a source that did not say its standing has one, rather than a
 * guess.
 */
enum CompanyStatus: string
{
    case Active = 'active';
    case Dissolving = 'dissolving';
    case Insolvent = 'insolvent';
    case Radiated = 'radiated';
    case Suspended = 'suspended';
    case Unknown = 'unknown';

    /**
     * The order a list puts companies in: the living first, then by how far from it — active, suspended, insolvent,
     * dissolving, radiated — and last those whose standing is unknown or not yet worked out. As SQL over the
     * `status` column, for an `order by`: the indexes that read companies in this order
     * (2026_12_10_100000_index_ext_companies_by_standing) are built on this very text, and a test keeps the two
     * equal — a query whose expression differed from the index's would sort every match again.
     */
    public const ORDER_SQL = "case status when 'active' then 0 when 'suspended' then 1 when 'insolvent' then 2 when 'dissolving' then 3 when 'radiated' then 4 else 5 end";

    /** The places {@see ORDER_SQL} gives, in order: 0 for the active, 5 for the unknown. */
    public const ORDER_PLACES = [0, 1, 2, 3, 4, 5];

    /**
     * Reduce a register's own word for a company's standing to the short set — ONRC's state names
     * (`radiată`, `funcțiune`, `întrerupere temporară de activitate`) and ANAF's registration state
     * (`RADIERE din data 03.03.2025`, `INREGISTRAT din data …`) alike, so both sources agree. Matched on the
     * word, not a code, so a renamed or added state still lands in the right place; a word not recognised is
     * honestly `unknown`.
     *
     * Radiation is read only where the phrase *begins* with it: "sediu radiat" (the office struck out) and
     * "denumire radiată ca urmare a sch denumirii" (the old name) are not a radiated company.
     */
    public static function fromRegisterWord(string $word): self
    {
        $text = mb_strtolower(trim($word));

        return match (true) {
            str_starts_with($text, 'radiat'), str_starts_with($text, 'radiere') => self::Radiated,
            str_contains($text, 'insolven'), str_contains($text, 'faliment'), str_contains($text, 'reorganizare judiciar') => self::Insolvent,
            str_contains($text, 'suspend'), str_contains($text, 'întrerup'), str_contains($text, 'intrerup'), str_contains($text, 'inactiv') => self::Suspended,
            str_contains($text, 'dizolv'), str_contains($text, 'lichidare') => self::Dissolving,
            str_contains($text, 'funcțiune'), str_contains($text, 'functiune'), str_contains($text, 'înregistrat'), str_contains($text, 'inregistrat') => self::Active,
            default => self::Unknown,
        };
    }

    /**
     * Most severe first — which standing a company takes when it holds several states at once: one both in
     * insolvency and suspended is insolvent; one radiated is radiated whatever else is noted.
     *
     * @return list<self>
     */
    public static function mostSevereFirst(): array
    {
        return [self::Radiated, self::Insolvent, self::Dissolving, self::Suspended, self::Active, self::Unknown];
    }

    /** Whether the company still trades, for the common "only the live ones" filter. */
    public function isLive(): bool
    {
        return $this === self::Active || $this === self::Suspended;
    }
}
