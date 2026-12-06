<?php

declare(strict_types=1);

namespace Tests\Feature\Companies\SnapshotSyncPostgresTest;

use Illuminate\Support\Facades\DB;
use Kern\Companies\Ingestion\SnapshotChanges;
use Kern\Companies\Ingestion\SnapshotRefused;
use Kern\Companies\Ingestion\SnapshotSync;
use Kern\Companies\Models\CompanyCaen;

/*
 * The snapshot sync on Postgres: the file COPYed into a temporary table, then the difference applied in one
 * transaction. The package's own suite covers the same rules on SQLite.
 */
beforeEach(function (): void {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('This lane checks the COPY path; the SQLite lane is the package suite.');
    }
});

/** @return array<string, string> the staged key of one authorised activity */
function activity(string $reg, string $code): array
{
    return ['reg_com' => $reg, 'caen_code' => $code, 'caen_version' => '2'];
}

/** @param  list<list<array<string, scalar>>>  $batches */
function sync(array $batches, int $maxRemovedPercent = 100, string $at = '2026-12-01 00:00:00'): SnapshotChanges
{
    return app(SnapshotSync::class)->sync(
        'ext_company_caen',
        ['reg_com', 'caen_code', 'caen_version'],
        $batches,
        ['source' => 'caen_authorized', 'created_at' => $at, 'updated_at' => $at],
        $maxRemovedPercent,
    );
}

/** @return list<string> */
function activities(): array
{
    return array_values(CompanyCaen::query()->orderBy('reg_com')->orderBy('caen_code')->get()
        ->map(static fn (CompanyCaen $row): string => "{$row->reg_com} {$row->caen_code}")->all());
}

it('removes what the file dropped, adds what it gained, and rewrites nothing else', function (): void {
    sync([[activity('J1', '4110'), activity('J1', '6820')], [activity('J2', '4120')]], 100, '2026-01-01 00:00:00');
    $kept = CompanyCaen::query()->where('caen_code', '4110')->sole();

    $changes = sync([[activity('J1', '4110'), activity('J2', '4120'), activity('J3', '4321'), activity('J3', '4321')]]);

    expect([$changes->inFile, $changes->added, $changes->removed])->toBe([4, 1, 1])
        ->and(activities())->toBe(['J1 4110', 'J2 4120', 'J3 4321'])
        ->and(CompanyCaen::query()->where('caen_code', '4110')->sole()->only(['created_at', 'updated_at']))
        ->toEqual($kept->only(['created_at', 'updated_at']));
});

it('stamps new rows with the constants', function (): void {
    sync([[activity('J1', '4110')]]);
    $row = CompanyCaen::query()->sole();

    expect($row->source)->toBe('caen_authorized')
        ->and($row->created_at?->toDateTimeString())->toBe('2026-12-01 00:00:00');
});

it('rolls a refused file back whole, and drops its staging table', function (): void {
    sync([[activity('J1', '4110'), activity('J2', '4120'), activity('J3', '4321'), activity('J4', '6820')]]);

    expect(fn () => sync([[activity('J1', '4110'), activity('J5', '7022')]], 10))
        ->toThrow(SnapshotRefused::class)
        ->and(activities())->toBe(['J1 4110', 'J2 4120', 'J3 4321', 'J4 6820'])
        ->and(DB::scalar("select count(*) from pg_class where relname like 'companies_staging_%'"))->toBe(0);
});
