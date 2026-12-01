<?php

declare(strict_types=1);

namespace Kern\Companies\Support;

/**
 * Money is kept as an integer of its minor unit — bani for the leu — never a float on a column. The
 * procurement APIs answer values as JSON numbers; this turns one into bani once, at the edge.
 */
final class Money
{
    /** Bani from a value in lei, or null where the source gave none. */
    public static function baniFromLei(int|float|string|null $lei): ?int
    {
        if ($lei === null || $lei === '') {
            return null;
        }

        // Round at the minor unit so a float like 22438.2 does not land on 2243819.
        return (int) round((float) $lei * 100);
    }
}
