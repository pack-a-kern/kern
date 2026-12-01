<?php

declare(strict_types=1);

use Kern\Companies\Enums\ProcurementKind;
use Kern\Companies\Models\CompanyProcurement;

function seedContract(string $externalId, string $cpv, ?string $supplierCui, int $valueBani): void
{
    CompanyProcurement::query()->create([
        'kind' => ProcurementKind::DirectAcquisition->value,
        'external_id' => $externalId,
        'object_name' => 'Example object',
        'cpv_code' => $cpv,
        'cpv_label' => 'Example CPV',
        'supplier_cui' => $supplierCui,
        'supplier_name' => 'EXAMPLE SRL',
        'authority_cui' => '4449402',
        'authority_name' => 'Comuna Example',
        'estimated_value_bani' => $valueBani,
        'closing_value_bani' => $valueBani,
        'finalized_at' => '2025-03-01 00:00:00',
        'source' => 'seap_od',
    ]);
}

it('reads procurement by CPV code: count, total value and recent records', function (): void {
    seedContract('A1', '42900000-5', '10789824', 7638000);
    seedContract('A2', '42900000-5', '22222222', 1000000);
    seedContract('B1', '09310000-5', '33333333', 500000);   // a different CPV, excluded

    $this->getJson('/api/companies/procurement?cpv=42900000-5')
        ->assertOk()
        ->assertJsonPath('cpv_code', '42900000-5')
        ->assertJsonPath('contracts_count', 2)
        ->assertJsonPath('total_value_bani', 8638000)
        ->assertJsonCount(2, 'records');
});

it('rejects a procurement query with no CPV', function (): void {
    $this->getJson('/api/companies/procurement')->assertStatus(422);
});
