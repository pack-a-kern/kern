<?php

declare(strict_types=1);

namespace Kern\Companies\Support;

/**
 * One field of a register row made ready for its column — shared by every source that writes the company
 * record (ONRC's file, ANAF's answer), so a value is cleaned the same way whichever source brought it.
 */
final class RegisterField
{
    /** Trimmed and cut to the column's width; blank, or not text at all, is null. */
    public static function text(mixed $value, int $max): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return mb_substr(trim($value), 0, $max);
    }

    /**
     * Text as UTF-8, whichever encoding the register's file used: the Ministry of Finance publishes some
     * editions in UTF-8 and others in the old Windows Romanian code page (CP1250), where "ş" is a byte that
     * is not valid UTF-8 on its own. Valid UTF-8 — plain ASCII included — passes through untouched.
     */
    public static function utf8(string $value): string
    {
        if (mb_check_encoding($value, 'UTF-8')) {
            return $value;
        }

        $converted = iconv('CP1250', 'UTF-8//IGNORE', $value);

        return $converted === false ? '' : $converted;
    }

    /** An address part behind its label ("nr. 24"), or empty where the register gives none. */
    public static function labelled(string $label, string $value): string
    {
        $value = trim($value);

        return $value === '' ? '' : "{$label} {$value}";
    }

    /** A postal code, or null — the registers write `0` (and ANAF an empty string) for "none". */
    public static function postalCode(mixed $value): ?string
    {
        $code = self::text($value, 12);

        return $code === '0' ? null : $code;
    }
}
