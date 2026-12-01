<?php

declare(strict_types=1);

use Kern\Companies\Models\Company;
use Kern\Companies\Queries\CompanySearch;

function seedCompany(string $cui, string $name, string $status = 'active'): Company
{
    return Company::create(['cui' => $cui, 'name' => $name, 'status' => $status, 'source' => 'anaf']);
}

it('finds a company by CUI, with or without the RO prefix', function (): void {
    seedCompany('100', 'ALPHA SRL');
    $search = app(CompanySearch::class);

    expect($search->byCui('100')?->name)->toBe('ALPHA SRL')
        ->and($search->byCui('RO100')?->name)->toBe('ALPHA SRL')
        ->and($search->byCui('999'))->toBeNull();
});

it('finds companies by name whatever the case, capped at the limit', function (): void {
    seedCompany('1', 'EXEMPLU HERASTRAU SRL');
    seedCompany('2', 'EXEMPLU DISTRIBUTIE SRL');
    seedCompany('3', 'ALTCEVA SRL');
    $search = app(CompanySearch::class);

    expect($search->byName('exemplu'))->toHaveCount(2)
        ->and($search->byName('exemplu', 1))->toHaveCount(1)
        ->and($search->byName('nimic'))->toHaveCount(0)
        ->and($search->byName(''))->toHaveCount(0);
});

it('treats a LIKE wildcard in the term as a literal character', function (): void {
    seedCompany('1', 'ALPHA SRL');
    seedCompany('2', 'BETA SRL');

    expect(app(CompanySearch::class)->byName('%'))->toHaveCount(0);
});
