<?php

declare(strict_types=1);

namespace Kern\Companies\Support;

/**
 * A value read from a source — a decoded JSON field, a spreadsheet cell, a database row — as the type the
 * code needs. Anything that is not the plain value expected (an array, an object, null) reads as empty, never
 * as PHP's string of it.
 */
final class Value
{
    /** The value as trimmed text; empty when it is not a scalar. */
    public static function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /** The value as a whole number, or null when it is not numeric. */
    public static function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    /** The value as a whole number; zero when it is not numeric (a count the database returned, say). */
    public static function int(mixed $value): int
    {
        return self::intOrNull($value) ?? 0;
    }
}
