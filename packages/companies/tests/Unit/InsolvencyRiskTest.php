<?php

declare(strict_types=1);

use Kern\Companies\Models\CompanyFinancial;
use Kern\Companies\Support\InsolvencyRisk;

/** One year's accounts, in thousands of lei for reading ease. */
function accounts(int $fixed, int $current, int $debts, int $equity, int $revenue, int $expenses): CompanyFinancial
{
    return new CompanyFinancial([
        'fiscal_year' => 2025,
        'fixed_assets_lei' => $fixed * 1000, 'current_assets_lei' => $current * 1000,
        'liabilities_lei' => $debts * 1000, 'equity_lei' => $equity * 1000,
        'total_revenue_lei' => $revenue * 1000, 'total_expenses_lei' => $expenses * 1000,
    ]);
}

it('reads a sound company as safe, at the bottom of the gauge', function (): void {
    // X1 0.4, X3 0.2, X4 4: Z'' = 2.624 + 1.344 + 4.2.
    $risk = InsolvencyRisk::of(accounts(400, 600, 200, 800, 1200, 1000));

    expect($risk?->toArray())->toBe(['z' => 8.17, 'risk' => 0, 'zone' => 'safe', 'ratios' => ['x1' => 0.4, 'x2' => 0.0, 'x3' => 0.2, 'x4' => 4.0]]);
});

it('places a middling one in the grey zone, between the bounds', function (): void {
    // X1 0.1, X3 0, X4 1.5: Z'' = 2.231, a quarter of the way down from 2.6 to 1.1.
    $risk = InsolvencyRisk::of(accounts(500, 500, 400, 600, 1000, 1000));

    expect($risk?->zone)->toBe('grey')
        ->and($risk?->z)->toBe(2.23)
        ->and($risk?->risk)->toBe(41);
});

it('reads debts past the assets and a loss as distress, at the top of the gauge', function (): void {
    $risk = InsolvencyRisk::of(accounts(500, 500, 1500, -500, 800, 1000));

    expect($risk?->zone)->toBe('distress')
        ->and($risk?->risk)->toBe(100)
        ->and($risk?->z)->toBeLessThan(InsolvencyRisk::DISTRESS_BELOW);
});

it('holds the equity cover of a company with no debts', function (): void {
    expect(InsolvencyRisk::of(accounts(500, 500, 0, 1000, 1000, 1000))?->x4)->toBe(10.0);
});

it('gives no estimate for assets too small to divide by, or a missing figure', function (): void {
    expect(InsolvencyRisk::of(accounts(0, 5, 1, 4, 10, 10)))->toBeNull();

    $missing = accounts(500, 500, 400, 600, 1000, 1000);
    $missing->liabilities_lei = null;

    expect(InsolvencyRisk::of($missing))->toBeNull();
});
