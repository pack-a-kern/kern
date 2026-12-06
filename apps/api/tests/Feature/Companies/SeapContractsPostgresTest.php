<?php

declare(strict_types=1);

namespace Tests\Feature\Companies\SeapContractsPostgresTest;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Kern\Companies\Ingestion\StagingTable;
use Kern\Companies\Models\SeapContract;
use Kern\Companies\Models\SeapContractLot;
use Kern\Companies\Models\SeapParty;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Sources\Seap\SeapContractAssembly;

/*
 * A contracts report's lines put back together as contracts, on Postgres: staged with COPY into a typed table,
 * read back a slice of notices at a time, written as contracts, lots and winners, and a notice read again
 * rewritten whole. The package's own suite covers the same rules, through the importer, on SQLite.
 */
beforeEach(function (): void {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('This lane checks the Postgres SQL; the SQLite lane is the package suite.');
    }
});

function party(string $name, string $cui): int
{
    return SeapParty::query()->create(['party_key' => "cui:{$cui}", 'cui' => $cui, 'name' => $name])->id;
}

function run(): SourceRun
{
    return SourceRun::query()->create([
        'id' => (string) Str::uuid(), 'source' => 'seap_od', 'status' => 'success', 'resource_id' => 'contracts-tiii',
        'started_at' => now(), 'finished_at' => now(),
    ]);
}

/** @return array<string, int|string|null> */
function line(int $authority, string $notice, string $lot, string $number, string $date, int $bani, int $winner, int $at): array
{
    $line = array_fill_keys(array_keys(SeapContractAssembly::LINE_TYPES), null);

    return [
        'award_notice_no' => $notice, 'lot_no' => $lot, 'contract_no' => $number, 'authority_id' => $authority,
        'contract_date' => $date, 'published_at' => $date, 'value_bani' => $bani, 'winner_id' => $winner,
        StagingTable::LINE => $at,
    ] + $line;
}

/** @param  list<array<string, int|string|null>>  $lines */
function assemble(array $lines, SourceRun $run): void
{
    $staging = StagingTable::typed(DB::connection(), SeapContractAssembly::LINE_TYPES);

    try {
        // In the table's own column order, as COPY reads it.
        $staging->copy(array_map(static fn (array $line): array => array_merge(array_fill_keys($staging->columns, null), $line), $lines));
        app(SeapContractAssembly::class)->assemble($staging, $run, 'contracts-tiii', now()->toDateTimeString());
    } finally {
        $staging->drop();
    }
}

it('keeps a contract its lines repeat once, sums one valued per lot, and keeps apart one number used twice', function (): void {
    $romsilva = party('ROMSILVA', '1590120');
    $iasi = party('SPITALUL SF. SPIRIDON IASI', '4701312');
    $cutline = party('CUTLINE WOOD', '53057350');
    $tunic = party('TUNIC PROD', '3573061');
    $transcom = party('TRANSCOM VIDELE', '22456840');

    assemble([
        line($romsilva, 'CAN1173907', '27', '1663', '2026-08-20', 25615000, $cutline, 1),
        line($iasi, 'CAN1124546', '174', '10991.1', '2024-03-13', 65771900, $tunic, 2),
        line($romsilva, 'CAN1173907', '28', '1663', '2026-08-20', 25615000, $cutline, 3),
        line($iasi, 'CAN1124546', '31', '10991.1', '2024-03-13', 21319200, $transcom, 4),
        line($romsilva, 'CAN1173907', '29', '1663', '2026-08-20', 25615000, $cutline, 5),
        line($iasi, 'CAN1124546', '175', '10991.1', '2024-03-13', 65771900, $tunic, 6),
    ], run());

    $values = SeapContract::query()->with('winners')->get()
        ->mapWithKeys(fn (SeapContract $contract): array => [(string) $contract->winners->first()?->name => $contract->value_bani])->sortKeys()->all();

    expect($values)->toBe(['CUTLINE WOOD' => 25615000, 'TRANSCOM VIDELE' => 21319200, 'TUNIC PROD' => 65771900])
        ->and(SeapContractLot::query()->count())->toBe(6)
        ->and(SeapContractLot::query()->whereNotNull('value_bani')->count())->toBe(0);

    // Read again without Transcom's line: its contract goes, Tunic's keeps its id.
    $kept = SeapContract::query()->whereHas('winners', fn ($winners) => $winners->whereKey($tunic))->sole()->id;
    assemble([
        line($iasi, 'CAN1124546', '174', '10991.1', '2024-03-13', 65771900, $tunic, 1),
        line($iasi, 'CAN1124546', '175', '10991.1', '2024-03-13', 65771900, $tunic, 2),
    ], run());

    expect(SeapContract::query()->where('award_notice_no', 'CAN1124546')->pluck('id')->all())->toBe([$kept])
        ->and(SeapContract::query()->where('award_notice_no', 'CAN1173907')->count())->toBe(1);
});
