<?php

declare(strict_types=1);

use Kern\Companies\Models\Company;
use Kern\Companies\Queries\CompanyFilter;
use Kern\Companies\Queries\CompanySearch;

function seedCompany(string $cui, string $name): Company
{
    return Company::create(['cui' => $cui, 'name' => $name, 'source' => 'anaf']);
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

it('puts the living companies first, then by how far from it, the unknown last', function (): void {
    foreach (['1' => 'radiated', '2' => null, '3' => 'active', '4' => 'dissolving', '5' => 'suspended', '6' => 'insolvent', '7' => 'unknown', '8' => 'active'] as $cui => $status) {
        Company::create(['cui' => (string) $cui, 'name' => "ACME {$cui} SRL", 'source' => 'onrc']);
        // Not mass-assignable: the standings job writes it, as this does.
        Company::query()->whereKey((string) $cui)->update(['status' => $status]);
    }
    $expected = ['3', '8', '5', '6', '4', '1', '2', '7'];

    expect(app(CompanySearch::class)->byName('ACME')->pluck('cui')->all())->toBe($expected)
        // A list filtered by nothing: the same order, then by CUI.
        ->and(array_map(static fn (Company $c): string => $c->cui, app(CompanySearch::class)->page(new CompanyFilter(), 1, 10)->companies))->toBe($expected);
});

it('orders an activity\'s companies by standing, then by registration number', function (): void {
    seedCoded('1', 'ALPHA SRL', 'J01/3/2020', '6201');
    Company::query()->whereKey('1')->update(['status' => 'radiated']);
    seedCoded('2', 'BETA SRL', 'J01/2/2020', '6201');
    Company::query()->whereKey('2')->update(['status' => 'active']);
    seedCoded('3', 'GAMMA SRL', 'J01/1/2020', '6201');
    Company::query()->whereKey('3')->update(['status' => 'suspended']);
    seedCoded('4', 'DELTA SRL', 'J01/0/2020', '6201');
    Company::query()->whereKey('4')->update(['status' => 'active']);

    expect(app(CompanySearch::class)->byCaen('6201')->pluck('cui')->all())->toBe(['4', '2', '3', '1'])
        ->and(array_map(static fn (Company $c): string => $c->cui, app(CompanySearch::class)->page(new CompanyFilter(caen: '6201'), 1, 10)->companies))->toBe(['4', '2', '3', '1']);

    // Paged across the standings: a page that starts among the active and ends among the others, and the last one.
    $page = static fn (int $n, int $size) => app(CompanySearch::class)->page(new CompanyFilter(caen: '6201'), $n, $size);
    expect(array_map(static fn (Company $c): string => $c->cui, $page(1, 3)->companies))->toBe(['4', '2', '3'])
        ->and($page(1, 3)->hasMore)->toBeTrue()
        ->and(array_map(static fn (Company $c): string => $c->cui, $page(2, 3)->companies))->toBe(['1'])
        ->and($page(2, 3)->hasMore)->toBeFalse()
        ->and(array_map(static fn (Company $c): string => $c->cui, $page(2, 1)->companies))->toBe(['2'])
        ->and($page(5, 1)->companies)->toBe([]);
});

it('orders by the very expression the standing indexes are built on', function (): void {
    $migration = require __DIR__ . '/../../database/migrations/2026_12_10_100000_index_ext_companies_by_standing.php';

    $byName = require __DIR__ . '/../../database/migrations/2026_12_10_100100_index_ext_companies_by_standing_name.php';

    expect($migration::ORDER)->toBe(Kern\Companies\Enums\CompanyStatus::ORDER_SQL)
        ->and($byName::ORDER)->toBe(Kern\Companies\Enums\CompanyStatus::ORDER_SQL);
});

it('puts the names that begin with the term first, then those that merely hold it, each the living first', function (): void {
    foreach (['10' => ['RECONSTRUCT SRL', 'active'], '11' => ['CONSTRUCT X SRL', 'radiated'], '12' => ['CONSTRUCT SRL', 'active'],
        '13' => ['AB CONSTRUCT SRL', 'radiated'], '15' => ['OTHER SRL', 'active']] as $cui => [$name, $status]) {
        seedCompany((string) $cui, $name);
        Company::query()->whereKey((string) $cui)->update(['status' => $status]);
    }
    $names = static fn (int $page, int $size): array => array_map(
        static fn (Company $c): string => $c->name,
        app(CompanySearch::class)->page(new CompanyFilter(term: 'construct'), $page, $size)->companies
    );

    expect(app(CompanySearch::class)->byName('construct')->pluck('name')->all())
        ->toBe(['CONSTRUCT SRL', 'CONSTRUCT X SRL', 'RECONSTRUCT SRL', 'AB CONSTRUCT SRL'])
        ->and($names(1, 10))->toBe(['CONSTRUCT SRL', 'CONSTRUCT X SRL', 'RECONSTRUCT SRL', 'AB CONSTRUCT SRL'])
        // Paged across the two parts.
        ->and($names(2, 3))->toBe(['AB CONSTRUCT SRL'])
        ->and($names(1, 1))->toBe(['CONSTRUCT SRL']);
});
