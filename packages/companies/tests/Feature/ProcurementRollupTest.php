<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Kern\Companies\Models\SeapParty;
use Kern\Companies\Sources\Seap\ProcurementRollup;

/**
 * The roll-up answers exactly as the records do (ADR 0032): every question it holds is asked first of the records,
 * before it is built, then of the roll-up — the same answer, and the second without reading a record.
 *
 * {@see procurementWorld()}, and two records of this year so the last twelve months hold something: a contract won
 * jointly, from a Braşov authority, and a direct acquisition of the Bucharest supplier.
 */
function recentProcurement(): void
{
    $world = procurementWorld();
    $other = SeapParty::query()->where('cui', '200')->firstOrFail();

    seapContract(['award_notice_no' => 'CAN9', 'authority_id' => $world['authority']->id, 'cpv_code' => '45000000-7', 'value_bani' => 70000,
        'contract_date' => now()->subMonths(2)->toDateString()], [$world['bucharest'], $other]);
    seapAcquisition(['number' => 'DA9', 'authority_id' => $world['authority']->id, 'supplier_id' => $world['bucharest']->id, 'title' => 'Toner',
        'value_bani' => 1200, 'finalized_at' => now()->subDays(10)->toDateTimeString()]);
    // Undated: in the totals, in no month.
    seapAcquisition(['number' => 'DA10', 'authority_id' => $other->id, 'supplier_id' => $world['bucharest']->id, 'value_bani' => 300, 'finalized_at' => null]);
}

/** Every question the roll-up holds, as the public pages ask it. */
const ROLLED_UP_QUESTIONS = [
    'summary' => '/api/companies/procurement/summary',
    'summary of contracts' => '/api/companies/procurement/summary?kind=contract',
    'summary of acquisitions' => '/api/companies/procurement/summary?kind=direct_acquisition',
    'summary, last 12 months' => '/api/companies/procurement/summary?period=last_12_months',
    'summary of a locality, either side' => '/api/companies/procurement/summary?locality=179141&side=either',
    'summary of a locality with its county' => '/api/companies/procurement/summary?county=83&locality=40198&side=either',
    'top authorities' => '/api/companies/procurement/top/authorities',
    'top authority, limit 1' => '/api/companies/procurement/top/authorities?limit=1',
    'top authorities, contracts' => '/api/companies/procurement/top/authorities?kind=contract',
    'top authorities, last 12 months' => '/api/companies/procurement/top/authorities?period=last_12_months',
    'top authorities of a locality' => '/api/companies/procurement/top/authorities?locality=40198&side=authority',
    'top suppliers' => '/api/companies/procurement/top/suppliers',
    'top suppliers, last 12 months' => '/api/companies/procurement/top/suppliers?period=last_12_months',
    'top suppliers of a locality' => '/api/companies/procurement/top/suppliers?locality=179141&side=supplier',
    'top cpv' => '/api/companies/procurement/top/cpv',
    'top cpv of a locality' => '/api/companies/procurement/top/cpv?locality=40198&side=either',
    'top localities' => '/api/companies/procurement/top/localities',
    'top localities of a county' => '/api/companies/procurement/top/localities?county=83&side=authority',
    'top localities, last 12 months' => '/api/companies/procurement/top/localities?period=last_12_months',
];

it('answers every question it holds exactly as the records do, without reading a record', function (): void {
    recentProcurement();

    $live = array_map(fn (string $uri): mixed => $this->getJson($uri)->assertOk()->json(), ROLLED_UP_QUESTIONS);

    app(ProcurementRollup::class)->rebuild();

    $read = [];
    DB::listen(static function ($query) use (&$read): void {
        $read[] = $query->sql;
    });

    foreach (ROLLED_UP_QUESTIONS as $name => $uri) {
        expect($this->getJson($uri)->assertOk()->json())->toEqual($live[$name], $name);
    }

    expect(array_filter($read, static fn (string $sql): bool => preg_match('/ext_seap_(contracts|direct_acquisitions)\b/', $sql) === 1))->toBe([]);
});

it('still reads the records for a question it does not hold', function (): void {
    recentProcurement();
    app(ProcurementRollup::class)->rebuild();

    $this->getJson('/api/companies/procurement/summary?supplier=RO100')->assertOk()->assertJsonPath('total', 6);
    $this->getJson('/api/companies/procurement/summary?from=2024-01-01')->assertOk()->assertJsonPath('total', 5);
});

it('counts the newest-first list from the roll-up, in the same order as before', function (): void {
    recentProcurement();
    $before = $this->getJson('/api/companies/procurement?per_page=50')->assertOk()->json();

    app(ProcurementRollup::class)->rebuild();

    expect($this->getJson('/api/companies/procurement?per_page=50')->assertOk()->json())->toEqual($before)
        // The undated one last.
        ->and($before['data'][array_key_last($before['data'])]['number'] ?? null)->toBe('DA10');
});

it('refuses a period beside a range, and a page past reading', function (): void {
    $this->getJson('/api/companies/procurement/summary?period=last_12_months&from=2024-01-01')->assertUnprocessable();
    $this->getJson('/api/companies/procurement/summary?period=last_week')->assertUnprocessable();
    // A page past where anyone reads: each kind's newest would be read that far.
    $this->getJson('/api/companies/procurement?page=10001')->assertUnprocessable();
});
