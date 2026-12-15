<?php

declare(strict_types=1);

use Kern\TaxRomania\Wallet\Services\AmountScale;

it('places an amount on the step its digits say', function (int $minor, int $edge): void {
    $written = (string) $minor;

    expect(AmountScale::lowerEdge(strlen($written), (int) $written[0]))->toBe($edge);
})->with([
    'under one unit' => [99, 0],
    'one unit' => [1_00, 1_00],
    '1,99' => [1_99, 1_00],
    '2' => [2_00, 2_00],
    '4,99' => [4_99, 2_00],
    '5' => [5_00, 5_00],
    '9,99' => [9_99, 5_00],
    '137,40' => [137_40, 100_00],
    '1.830' => [1_830_00, 1_000_00],
    '25.000' => [25_000_00, 20_000_00],
    'the largest whole number' => [PHP_INT_MAX, 5_000_000_000_000_000_000],
]);

it('steps along the scale', function (int $edge, int $next): void {
    expect(AmountScale::nextEdge($edge))->toBe($next);
})->with([
    'nought to one unit' => [0, 1_00],
    '1 to 2' => [1_00, 2_00],
    '2 to 5' => [2_00, 5_00],
    '5 to 10' => [5_00, 10_00],
    '50 to 100' => [50_00, 100_00],
    '20.000 to 50.000' => [20_000_00, 50_000_00],
    // 5 × 10^18 has no next power of ten that fits a whole number: the scale ends there.
    'the top of the column' => [5_000_000_000_000_000_000, PHP_INT_MAX],
]);
