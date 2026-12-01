<?php

declare(strict_types=1);

use Kern\Companies\Support\Money;

it('turns lei into bani, rounding at the minor unit', function (): void {
    expect(Money::baniFromLei(22438.2))->toBe(2243820)
        ->and(Money::baniFromLei(200000))->toBe(20000000)
        ->and(Money::baniFromLei(0))->toBe(0)
        ->and(Money::baniFromLei('4711.43'))->toBe(471143)
        ->and(Money::baniFromLei(null))->toBeNull()
        ->and(Money::baniFromLei(''))->toBeNull();
});
