<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Kern\Companies\Ingestion\SnapshotRefused;
use Kern\Companies\Ingestion\SnapshotSync;
use Kern\Companies\Models\CompanyCaen;

/** @return array<string, string> one authorised activity, as the importer stages it: its key */
function activity(string $reg, string $code): array
{
    return ['reg_com' => $reg, 'caen_code' => $code, 'caen_version' => '2'];
}

/** Sync `ext_company_caen` to these batches, new rows stamped with `$at`. */
function syncActivities(array $batches, int $maxRemovedPercent = 100, string $at = '2026-12-01 00:00:00'): Kern\Companies\Ingestion\SnapshotChanges
{
    return app(SnapshotSync::class)->sync(
        'ext_company_caen',
        ['reg_com', 'caen_code', 'caen_version'],
        $batches,
        ['source' => 'caen_authorized', 'created_at' => $at, 'updated_at' => $at],
        $maxRemovedPercent,
    );
}

/** @return list<string> the table, as "reg_com caen_code" */
function activities(): array
{
    return CompanyCaen::query()->orderBy('reg_com')->orderBy('caen_code')->get()
        ->map(static fn (CompanyCaen $row): string => "{$row->reg_com} {$row->caen_code}")->all();
}

it('fills an empty table from the file, across batches', function (): void {
    $changes = syncActivities([[activity('J1', '4110'), activity('J1', '6820')], [activity('J2', '4120')]]);

    expect([$changes->inFile, $changes->added, $changes->removed])->toBe([3, 3, 0])
        ->and(activities())->toBe(['J1 4110', 'J1 6820', 'J2 4120']);
});

it('removes what the file dropped, adds what it gained, and leaves the rest untouched', function (): void {
    syncActivities([[activity('J1', '4110'), activity('J1', '6820'), activity('J2', '4120')]], 100, '2026-01-01 00:00:00');
    $kept = CompanyCaen::query()->where('caen_code', '4110')->sole();

    $changes = syncActivities([[activity('J1', '4110'), activity('J2', '4120'), activity('J3', '4321')]]);
    $after = CompanyCaen::query()->where('caen_code', '4110')->sole();

    expect([$changes->inFile, $changes->added, $changes->removed])->toBe([3, 1, 1])
        ->and(activities())->toBe(['J1 4110', 'J2 4120', 'J3 4321'])
        // Not rewritten: the row as first written.
        ->and($after->created_at->toDateString())->toBe($kept->created_at->toDateString())
        ->and($after->updated_at->toDateString())->toBe('2026-01-01');
});

it('stamps each new row with the constants', function (): void {
    syncActivities([[activity('J1', '4110'), activity('J2', '4120')]]);

    expect(CompanyCaen::query()->pluck('source')->unique()->all())->toBe(['caen_authorized']);
});

it('keeps once a row the file repeats', function (): void {
    expect(syncActivities([[activity('J1', '4110'), activity('J1', '4110')]])->added)->toBe(1)
        ->and(activities())->toBe(['J1 4110']);
});

it('refuses a file with no rows and leaves the table as it was', function (): void {
    syncActivities([[activity('J1', '4110')]]);

    expect(fn () => syncActivities([]))->toThrow(SnapshotRefused::class, 'no rows')
        ->and(activities())->toBe(['J1 4110']);
});

it('refuses a file that would remove more of the table than allowed, changing nothing', function (): void {
    syncActivities([[activity('J1', '4110'), activity('J2', '4120'), activity('J3', '4321'), activity('J4', '6820')]]);

    // Half the table gone — a truncated download looks exactly like this.
    expect(fn () => syncActivities([[activity('J1', '4110'), activity('J2', '4120'), activity('J5', '7022')]], 10))
        ->toThrow(SnapshotRefused::class, 'more than the 10% allowed')
        ->and(activities())->toBe(['J1 4110', 'J2 4120', 'J3 4321', 'J4 6820']);
});

it('leaves no staging table behind, refused or not', function (): void {
    syncActivities([[activity('J1', '4110')]]);

    try {
        syncActivities([]);
    } catch (SnapshotRefused) {
        // Refused on purpose: what is checked is that its staging table went too.
    }

    expect(DB::select("select name from sqlite_temp_master where type = 'table'"))->toBe([]);
});
