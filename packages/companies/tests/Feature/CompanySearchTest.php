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
    seedCompany('3', 'SUTA LA 100% SRL');
    seedCompany('4', 'AXB SRL');

    // On both databases: the escape is named in the query, not left to the engine's default.
    expect(app(CompanySearch::class)->byName('%')->pluck('cui')->all())->toBe(['3'])
        ->and(app(CompanySearch::class)->byName('A_B'))->toHaveCount(0);
});

/** A company with a registration number and a principal activity. */
function seedCoded(string $cui, string $name, string $regCom, ?string $caen): Company
{
    return Company::create(['cui' => $cui, 'name' => $name, 'source' => 'onrc',
        'reg_com' => $regCom, 'caen_code' => $caen, 'caen_revision' => $caen === null ? null : 'rev2']);
}

it('pages a code\'s companies by registration number, principal and authorised once each, past a number with no company', function (): void {
    config(['companies.search.max_results' => 2]);
    app()->forgetInstance(Kern\Companies\Config\CompaniesConfig::class);
    app()->forgetInstance(Kern\Companies\Config\SearchConfig::class);
    app()->forgetInstance(CompanySearch::class);

    seedCoded('3', 'ALFA SRL', 'J40/3/2020', '6201');                       // principal, and authorised too
    seedCoded('1', 'ZETA SRL', 'J40/1/2020', null);                         // authorised only
    seedCoded('5', 'BETA SRL', 'J40/5/2020', '6201');
    foreach ([['J40/1/2020', '6201'], ['J40/2/2020', '6201'], ['J40/3/2020', '6201']] as [$regCom, $code]) {
        // J40/2/2020 is authorised but has no company row: passed over, not a gap in the page.
        Kern\Companies\Models\CompanyCaen::query()->create(['reg_com' => $regCom, 'caen_code' => $code,
            'caen_version' => '2', 'source' => 'onrc']);
    }

    $search = app(CompanySearch::class);

    expect($search->byCaen('6201')->pluck('reg_com')->all())->toBe(['J40/1/2020', 'J40/3/2020'])
        ->and($search->byCaen('6201', includeAuthorized: false)->pluck('reg_com')->all())->toBe(['J40/3/2020', 'J40/5/2020'])
        // A name narrows it, and the result is then by name.
        ->and($search->byCaen('6201', term: 'a srl')->pluck('name')->all())->toBe(['ALFA SRL', 'BETA SRL']);
});
