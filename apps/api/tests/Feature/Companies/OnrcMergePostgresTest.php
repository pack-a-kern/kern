<?php

declare(strict_types=1);

namespace Tests\Feature\Companies\OnrcMergePostgresTest;

use Illuminate\Support\Facades\DB;
use Kern\Companies\Enums\CompanyStatus;
use Kern\Companies\Ingestion\CompanyChanges;
use Kern\Companies\Ingestion\CompanyStandings;
use Kern\Companies\Ingestion\SnapshotRefused;
use Kern\Companies\Ingestion\SnapshotSync;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyState;
use Kern\Companies\Models\CompanyTaxStatus;
use Kern\Companies\Sources\Onrc\CompanyMerge;

/*
 * The ONRC writes on Postgres: the firm register merged (only new and changed companies written, unlisted ones
 * marked), the states applied as a keyless snapshot, and a company's standing read from them. The package's
 * own suite covers the same rules, through the importers, on SQLite.
 */
beforeEach(function (): void {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('This lane checks the Postgres SQL; the SQLite lane is the package suite.');
    }

    CompanyState::query()->insert([
        ['code' => 1048, 'label' => 'funcțiune', 'status' => 'active', 'main' => true],
        ['code' => 1084, 'label' => 'radiată', 'status' => 'radiated', 'main' => true],
        ['code' => 2069, 'label' => 'sediu expirat', 'status' => 'unknown', 'main' => false],
    ]);
});

/** @return array<string, string|int|null> */
function firm(string $cui, string $reg, string $name, int $line): array
{
    return [
        'cui' => $cui, 'reg_com' => $reg, 'name' => $name, 'legal_form' => 'SRL', 'place_name_id' => null, 'address' => null, 'postal_code' => null, 'registered_at' => '2020-01-02',
        'line' => $line,
    ];
}

/** @param  list<array<string, string|int|null>>  $firms */
function merge(array $firms, string $at, int $maxMissingPercent = 100): CompanyChanges
{
    return app(CompanyMerge::class)->merge([$firms], "evidence-{$at}", $at, $maxMissingPercent);
}

/** @param  list<array{0: string, 1: int}>  $pairs */
function states(array $pairs): void
{
    app(SnapshotSync::class)->sync(
        'ext_company_state_codes',
        ['reg_com', 'code'],
        [array_map(static fn (array $pair): array => ['reg_com' => $pair[0], 'code' => $pair[1]], $pairs)],
        [],
        100,
    );
}

function standing(string $cui): ?CompanyStatus
{
    // As the import does once the merge is written.
    app(CompanyStandings::class)->refresh([$cui]);

    return Company::query()->where('cui', $cui)->sole()->status;
}

it('inserts new companies as the file gives them, and writes nothing for an unchanged file', function (): void {
    $first = merge([firm('1', 'J1', 'UNU SRL', 1), firm('2', 'J2', 'DOI SRL', 2), firm('3', 'J3', 'TREI SRL', 3)], '2026-12-01 00:00:00');

    expect([$first->inFile, $first->added, $first->changed])->toBe([3, 3, 0]);

    $again = merge([firm('1', 'J1', 'UNU SRL', 1), firm('2', 'J2', 'DOI SRL', 2), firm('3', 'J3', 'TREI SRL', 3)], '2026-12-02 00:00:00');

    expect([$again->added, $again->changed, $again->missing, $again->returned])->toBe([0, 0, 0, 0])
        ->and(Company::query()->where('updated_at', '>', '2026-12-01 12:00:00')->count())->toBe(0);
});

it('rewrites a changed company, marks an unlisted one, keeps the last of a repeated one, and refuses a broken file', function (): void {
    merge([firm('1', 'J1', 'UNU SRL', 1), firm('2', 'J2', 'DOI SRL', 2)], '2026-12-01 00:00:00');

    expect(fn () => merge([firm('1', 'J1', 'UNU SRL', 1)], '2026-12-02 00:00:00', 10))
        ->toThrow(SnapshotRefused::class, 'more than the 10% allowed');
    expect(Company::query()->whereNotNull('missing_since')->count())->toBe(0);

    $changes = merge([firm('1', 'J1', 'UNU', 1), firm('1', 'J1', 'UNU SRL NOU', 2)], '2026-12-02 00:00:00');

    expect([$changes->inFile, $changes->changed, $changes->missing])->toBe([1, 1, 1])
        ->and(Company::query()->where('cui', '1')->sole()->name)->toBe('UNU SRL NOU')
        ->and(Company::query()->where('cui', '2')->sole()->missing_since)->not->toBeNull();

    $back = merge([firm('1', 'J1', 'UNU SRL NOU', 1), firm('2', 'J2', 'DOI SRL', 2)], '2026-12-03 00:00:00');

    expect([$back->changed, $back->returned])->toBe([0, 1])
        ->and(Company::query()->where('cui', '2')->sole()->missing_since)->toBeNull();
});

it('reads a standing from the states, the most severe winning, then from ANAF, then unknown', function (): void {
    merge([firm('1', 'J1', 'UNU SRL', 1), firm('2', 'J2', 'DOI SRL', 2), firm('3', 'J3', 'TREI SRL', 3)], '2026-12-01 00:00:00');
    states([['J1', 1048], ['J1', 2069], ['J2', 1048], ['J2', 1084]]);
    CompanyTaxStatus::query()->create([
        'cui' => '3', 'found' => true, 'vat_payer' => false, 'cash_vat' => false, 'split_vat' => false, 'inactive' => false,
        'efactura' => false, 'registration_status' => 'radiated', 'checked_at' => now(), 'source' => 'anaf',
    ]);

    expect(standing('1'))->toBe(CompanyStatus::Active)       // the mention 2069 never sets it
        ->and(standing('2'))->toBe(CompanyStatus::Radiated)
        ->and(standing('3'))->toBe(CompanyStatus::Radiated);  // no ONRC state: ANAF's word

    states([['J1', 1048], ['J1', 2069], ['J2', 1048]]);

    expect(standing('2'))->toBe(CompanyStatus::Active);
});

it('inserts a new company with its standing, so a full load writes each row once', function (): void {
    states([['J1', 1048], ['J2', 1084]]);
    CompanyTaxStatus::query()->create([
        'cui' => '3', 'found' => true, 'vat_payer' => false, 'cash_vat' => false, 'split_vat' => false, 'inactive' => false,
        'efactura' => false, 'registration_status' => 'radiated', 'checked_at' => now(), 'source' => 'anaf',
    ]);

    merge([firm('1', 'J1', 'UNU SRL', 1), firm('2', 'J2', 'DOI SRL', 2), firm('3', 'J3', 'TREI SRL', 3), firm('4', 'J4', 'PATRU SRL', 4)], '2026-12-01 00:00:00');

    // Read as inserted: no refresh in between.
    expect(Company::query()->orderBy('cui')->pluck('status')->all())
        ->toBe([CompanyStatus::Active, CompanyStatus::Radiated, CompanyStatus::Radiated, CompanyStatus::Unknown])
        ->and(app(CompanyStandings::class)->refreshTouchedAt('2026-12-01 00:00:00'))->toBe(0);
});

it('works out the whole register in one pass the same as company by company, writing only what moved', function (): void {
    merge([firm('1', 'J1', 'UNU SRL', 1), firm('2', 'J2', 'DOI SRL', 2), firm('3', 'J3', 'TREI SRL', 3)], '2026-12-01 00:00:00');
    states([['J1', 1048], ['J1', 2069], ['J2', 1048], ['J2', 1084]]);

    expect(app(CompanyStandings::class)->refreshAll())->toBe(2)
        ->and(Company::query()->orderBy('cui')->pluck('status')->all())
        ->toBe([CompanyStatus::Active, CompanyStatus::Radiated, CompanyStatus::Unknown])
        ->and(app(CompanyStandings::class)->refreshAll())->toBe(0);
});
