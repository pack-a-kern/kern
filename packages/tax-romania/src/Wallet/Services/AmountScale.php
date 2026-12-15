<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Wallet\Services;

/**
 * The amounts a person would type, as a scale: 1, 2, 5, 10, 20, 50, 100 … of a currency.
 *
 * The amount filter's histogram is drawn on it and its slider stops on it, so every figure either
 * offers is one somebody could have typed — never 137,40 — and the steps grow with the amounts, the way
 * money is spread: a ledger holds many coffees, fewer rents and a car, and an even scale would give
 * the coffees one bar and the car twenty empty ones.
 *
 * An amount's place on it follows from how it is written: its number of digits says the power of
 * ten, its first digit which of 1, 2 and 5 it has passed. That is what lets the database sort amounts
 * onto the scale with a query that is fixed text rather than one assembled from the edges.
 */
final class AmountScale
{
    /** Minor units in one major unit: every currency the wallet records is kept to two places. */
    public const int MINOR_PER_MAJOR = 100;

    /**
     * The lower edge, in minor units, of the step an amount written with `$digits` digits and leading
     * with `$lead` falls on. Anything under one major unit shares the one step from nought.
     */
    public static function lowerEdge(int $digits, int $lead): int
    {
        $edge = self::stepOf($lead) * self::powerOfTen($digits - 1);

        return $edge < self::MINOR_PER_MAJOR ? 0 : $edge;
    }

    /**
     * The edge after `$edge` on the scale: one major unit after nought, then 1 → 2 → 5 → 10 of each
     * power. The scale ends at the largest whole number: an amount near the top of the column has no
     * next power of ten to step to, and its step simply reaches the end.
     */
    public static function nextEdge(int $edge): int
    {
        if ($edge < self::MINOR_PER_MAJOR) {
            return self::MINOR_PER_MAJOR;
        }

        $power = 1;

        while ($power <= intdiv($edge, 10)) {
            $power *= 10;
        }

        return match (intdiv($edge, $power)) {
            1 => 2 * $power,
            2 => 5 * $power,
            default => $power <= intdiv(PHP_INT_MAX, 10) ? 10 * $power : PHP_INT_MAX,
        };
    }

    /** Which of 1, 2 and 5 a leading digit has passed. */
    private static function stepOf(int $lead): int
    {
        return match (true) {
            $lead >= 5 => 5,
            $lead >= 2 => 2,
            default => 1,
        };
    }

    private static function powerOfTen(int $exponent): int
    {
        return $exponent <= 0 ? 1 : 10 ** $exponent;
    }
}
