<?php

declare(strict_types=1);

namespace Kern\Companies\Support;

/**
 * The CUI, reduced to the digits every source agrees on (ADR 0011's normalisation, for the one identifier
 * this record is keyed by). A VAT-registered company's code is often written with an `RO` prefix and a
 * space; a register writes it plain; the key is the same number either way.
 */
final class FiscalCode
{
    /** A CUI's length at most: up to nine digits and a check digit. */
    private const MAX_DIGITS = 10;

    /** As long as `ext_company_procurement.supplier_foreign_code` holds. */
    private const MAX_FOREIGN_LENGTH = 32;

    /**
     * The digits of a fiscal code, without leading zeros, or null where there are none to take. A CUI is a
     * number: ANAF answers it as a JSON number, so "0123" read from a file and 123 in ANAF's answer must be the
     * same key, or the company is checked for ever and never recorded. "0" alone — the ONRC's placeholder for
     * a sole trader with no code — is no code at all. Only digits, after an optional `RO`, are a CUI: a
     * foreign code (`DE123456789`, `10554885-2-43`) stripped to its digits would name some Romanian company,
     * and more than ten digits is not one CUI either (two codes in a cell, an 11-digit partita IVA).
     */
    public static function normalize(?string $raw): ?string
    {
        if ($raw === null || preg_match('/^(?:RO)?(\d+)$/i', (string) preg_replace('/\s+/', '', $raw), $m) !== 1) {
            return null;
        }

        $digits = ltrim($m[1], '0');

        return $digits === '' || strlen($digits) > self::MAX_DIGITS ? null : $digits;
    }

    /**
     * A code that is not a Romanian CUI, as the source wrote it — a foreign VAT or register number — or null
     * where the value is a CUI, or holds no code at all (empty, "N/A", ONRC's "0").
     */
    public static function foreign(?string $raw): ?string
    {
        $raw = trim((string) $raw);

        if (self::normalize($raw) !== null || preg_match('/[1-9]/', $raw) !== 1) {
            return null;
        }

        return mb_substr($raw, 0, self::MAX_FOREIGN_LENGTH);
    }

    /**
     * A source that writes a party as "<code> <name>" — the procurement APIs do, for a supplier and a
     * contracting authority alike. The leading token is the fiscal code; the rest is the name.
     *
     * @return array{code: string|null, name: string}
     */
    public static function splitLabelled(string $value): array
    {
        $value = trim($value);

        if ($value === '') {
            return ['code' => null, 'name' => ''];
        }

        $parts = preg_split('/\s+/', $value, 2) ?: [$value];
        $code = self::normalize($parts[0]);

        // Only a leading token that is actually a code is taken as one; otherwise the whole is the name.
        if ($code === null) {
            return ['code' => null, 'name' => $value];
        }

        return ['code' => $code, 'name' => trim($parts[1] ?? '')];
    }
}
