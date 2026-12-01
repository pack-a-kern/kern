<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyCase;
use Kern\Companies\Models\CompanyProcurement;
use Kern\Companies\Models\CompanyProcurementStat;
use Kern\Companies\Models\CompanyTaxStatus;
use Kern\Companies\Queries\CompanyProfile;

it('assembles the whole profile for a company', function (): void {
    Company::create(['cui' => '100', 'name' => 'EXEMPLU SRL', 'status' => 'active', 'source' => 'anaf']);
    CompanyTaxStatus::create([
        'cui' => '100', 'vat_payer' => true, 'cash_vat' => false, 'split_vat' => false,
        'inactive' => false, 'efactura' => true, 'checked_at' => Carbon::now(), 'source' => 'anaf',
    ]);
    CompanyProcurementStat::create(['cui' => '100', 'contracts_count' => 3, 'total_value_bani' => 500000]);
    CompanyCase::create(['cui' => '100', 'case_number' => '1/2024', 'party_count' => 2, 'source' => 'portal']);

    foreach (['a', 'b'] as $i => $id) {
        CompanyProcurement::create([
            'kind' => 'direct_acquisition', 'external_id' => $id, 'object_name' => "Contract {$id}",
            'supplier_cui' => '100', 'source' => 'elicitatie', 'finalized_at' => Carbon::now()->subDays($i),
        ]);
    }

    $profile = app(CompanyProfile::class)->forCui('100');

    expect($profile)->not->toBeNull()
        ->and($profile->company->name)->toBe('EXEMPLU SRL')
        ->and($profile->taxStatus?->vat_payer)->toBeTrue()
        ->and($profile->procurement?->contracts_count)->toBe(3)
        ->and($profile->caseCount)->toBe(1)
        ->and($profile->recentContracts)->toHaveCount(2)
        ->and($profile->recentContracts->first()->external_id)->toBe('a');
});

it('is null for a company it does not have', function (): void {
    expect(app(CompanyProfile::class)->forCui('404'))->toBeNull();
});
