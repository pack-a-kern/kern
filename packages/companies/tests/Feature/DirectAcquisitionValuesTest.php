<?php

declare(strict_types=1);

use Kern\Companies\Models\CompanyProcurementStat;
use Kern\Companies\Models\SeapDirectAcquisition;
use Kern\Companies\Sources\Seap\DirectAcquisitionValues;
use Kern\Companies\Sources\Seap\ProcurementStats;

/**
 * ADP Oradea's pork, as SEAP has it: DAN2731305 typed at 62 427 401 511,30 lei on 16 April, corrected by
 * DAN2734431 at 62 427,40 lei on 20 April — same authority, same supplier. The limit is 1 000 000 lei (TestCase).
 *
 * @return array{wrong: SeapDirectAcquisition, right: SeapDirectAcquisition, authority: Kern\Companies\Models\SeapParty, supplier: Kern\Companies\Models\SeapParty}
 */
function oradeaPork(): array
{
    $authority = seapParty('ADMINISTRATIA DOMENIULUI PUBLIC SA', '7997507');
    $supplier = seapParty('UNICARM SRL', '6531770');
    $common = ['authority_id' => $authority->id, 'supplier_id' => $supplier->id];

    return [
        'wrong' => seapAcquisition($common + ['number' => 'DAN2731305', 'title' => 'Muschiulet de porc', 'value_bani' => 6242740151130, 'published_at' => '2026-04-16', 'finalized_at' => '2026-04-16']),
        'right' => seapAcquisition($common + ['number' => 'DAN2734431', 'title' => 'Muschiulet de porc', 'value_bani' => 6242740, 'published_at' => '2026-04-20', 'finalized_at' => '2026-04-20']),
        'authority' => $authority,
        'supplier' => $supplier,
    ];
}

it('replaces a typed value by the notice that corrects it, and hides the wrong one', function (): void {
    ['wrong' => $wrong, 'right' => $right] = oradeaPork();

    expect(app(DirectAcquisitionValues::class)->check())->toBe(['replaced' => 1, 'suspect' => 0])
        ->and($wrong->fresh()?->superseded_by_id)->toBe($right->id)
        ->and($wrong->fresh()?->value_suspect)->toBeFalse();

    $this->getJson('/api/companies/procurement?authority=7997507')
        ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.number', 'DAN2734431');
    $this->getJson('/api/companies/procurement/summary?authority=7997507')
        ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('total_value_bani', 6242740);
    $this->getJson('/api/companies/procurement/top/suppliers')
        ->assertOk()->assertJsonPath('data.0.value_bani', 6242740);

    // Still found by its own id, pointing at the correction.
    $this->getJson("/api/companies/procurement/direct_acquisition/{$wrong->id}")
        ->assertOk()->assertJsonPath('superseded_by.number', 'DAN2734431')->assertJsonPath('superseded_by.id', $right->id);
});

it('marks a large value nothing corrects suspect: listed and counted, never summed', function (): void {
    $authority = seapParty('Comuna Exemplu', '111');
    $supplier = seapParty('FURNIZOR SRL', '222');
    seapAcquisition(['number' => 'DAN1', 'authority_id' => $authority->id, 'supplier_id' => $supplier->id, 'value_bani' => 11600034000, 'published_at' => '2026-06-23']);
    seapAcquisition(['number' => 'DAN2', 'authority_id' => $authority->id, 'supplier_id' => $supplier->id, 'value_bani' => 50000, 'published_at' => '2026-06-24']);

    expect(app(DirectAcquisitionValues::class)->check())->toBe(['replaced' => 0, 'suspect' => 1]);

    $this->getJson('/api/companies/procurement?authority=111')
        ->assertOk()->assertJsonPath('total', 2)
        ->assertJsonPath('data.1.number', 'DAN1')->assertJsonPath('data.1.value_suspect', true)->assertJsonPath('data.1.value_bani', 11600034000);
    $this->getJson('/api/companies/procurement/summary?authority=111')
        ->assertOk()->assertJsonPath('total', 2)->assertJsonPath('total_value_bani', 50000);
});

it('does not take a correction from another supplier, outside the window, or when two would fit', function (): void {
    ['wrong' => $wrong, 'authority' => $authority, 'supplier' => $supplier] = oradeaPork();
    SeapDirectAcquisition::query()->where('number', 'DAN2734431')->delete();
    $other = seapParty('ALT FURNIZOR SRL', '333');
    seapAcquisition(['number' => 'X1', 'authority_id' => $authority->id, 'supplier_id' => $other->id, 'value_bani' => 6242740, 'published_at' => '2026-04-17']);
    seapAcquisition(['number' => 'X2', 'authority_id' => $authority->id, 'supplier_id' => $supplier->id, 'value_bani' => 6242740, 'published_at' => '2026-07-01']);

    app(DirectAcquisitionValues::class)->check();
    expect($wrong->fresh()?->superseded_by_id)->toBeNull()->and($wrong->fresh()?->value_suspect)->toBeTrue();

    seapAcquisition(['number' => 'X3', 'authority_id' => $authority->id, 'supplier_id' => $supplier->id, 'value_bani' => 6242740, 'published_at' => '2026-04-18']);
    seapAcquisition(['number' => 'X4', 'authority_id' => $authority->id, 'supplier_id' => $supplier->id, 'value_bani' => 624274, 'published_at' => '2026-04-19']);

    app(DirectAcquisitionValues::class)->check();
    expect($wrong->fresh()?->superseded_by_id)->toBeNull()->and($wrong->fresh()?->value_suspect)->toBeTrue();
});

it('turns a suspect into a replaced one when the correction arrives later, and leaves the roll-up without the typo', function (): void {
    ['wrong' => $wrong, 'right' => $right] = oradeaPork();
    $right->update(['published_at' => null]);

    app(DirectAcquisitionValues::class)->check();
    expect($wrong->fresh()?->value_suspect)->toBeTrue();

    $right->update(['published_at' => '2026-04-20']);
    app(DirectAcquisitionValues::class)->check();
    app(ProcurementStats::class)->rebuild();

    expect($wrong->fresh()?->value_suspect)->toBeFalse()
        ->and($wrong->fresh()?->superseded_by_id)->toBe($right->id)
        ->and(CompanyProcurementStat::query()->where('cui', '6531770')->first()?->only(['contracts_count', 'total_value_bani']))
        ->toBe(['contracts_count' => 1, 'total_value_bani' => 6242740]);
});
