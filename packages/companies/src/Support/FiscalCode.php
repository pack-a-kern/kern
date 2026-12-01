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
    /** The digits of a fiscal code, or null where there are none to take. */
    public static function normalize(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $digits = preg_replace('/\D+/', '', $raw) ?? '';

        return $digits === '' ? null : $digits;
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
