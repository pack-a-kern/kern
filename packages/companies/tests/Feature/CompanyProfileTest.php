<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Kern\Companies\Models\CaenCode;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyCaen;
use Kern\Companies\Models\CompanyCase;
use Kern\Companies\Models\CompanyProcurementStat;
use Kern\Companies\Models\CompanyTaxStatus;
use Kern\Companies\Models\TerritorialUnit;
use Kern\Companies\Queries\CompanyProfile;

it('assembles the whole profile for a company', function (): void {
    Company::create(['cui' => '100', 'name' => 'EXEMPLU SRL', 'source' => 'anaf']);
    CompanyTaxStatus::create([
        'cui' => '100', 'found' => true, 'vat_payer' => true, 'cash_vat' => false, 'split_vat' => false,
        'inactive' => false, 'efactura' => true, 'checked_at' => Carbon::now(), 'source' => 'anaf',
    ]);
    CompanyProcurementStat::create(['cui' => '100', 'contracts_count' => 3, 'total_value_bani' => 500000]);
    CompanyCase::create(['cui' => '100', 'case_number' => '1/2024', 'party_count' => 2, 'source' => 'portal']);
    foreach ([2024 => 900, 2022 => 500, 2023 => 700] as $year => $turnover) {
        Kern\Companies\Models\CompanyFinancial::query()->create(['cui' => '100', 'fiscal_year' => $year, 'turnover_lei' => $turnover, 'equity_lei' => 50, 'source' => 'mf']);
    }

    $authority = seapParty('Comuna Exemplu', '4449402');
    $company = seapParty('EXEMPLU SRL', '100');
    seapAcquisition(['number' => 'DA1', 'authority_id' => $authority->id, 'supplier_id' => $company->id, 'title' => 'Older', 'finalized_at' => Carbon::now()->subDays(2)]);
    seapContract(['award_notice_no' => 'CAN1', 'authority_id' => $authority->id, 'title' => 'Newest', 'contract_date' => Carbon::now()], [$company]);
    // Someone else's contract is not this company's.
    seapContract(['award_notice_no' => 'CAN2', 'authority_id' => $authority->id, 'contract_date' => Carbon::now()], [seapParty('ALTA SRL', '200')]);

    $profile = app(CompanyProfile::class)->forCui('100');

    expect($profile)->not->toBeNull()
        ->and($profile->company->name)->toBe('EXEMPLU SRL')
        ->and($profile->taxStatus?->vat_payer)->toBeTrue()
        ->and($profile->procurement?->contracts_count)->toBe(3)
        ->and($profile->caseCount)->toBe(1)
        // Every year filed, oldest first.
        ->and(array_map(static fn ($year): int => $year->fiscal_year, $profile->financialYears))->toBe([2022, 2023, 2024])
        ->and($profile->recentProcurement)->toHaveCount(2)
        ->and($profile->recentProcurement[0]->title)->toBe('Newest')
        ->and($profile->recentProcurement[1]->number)->toBe('DA1');
});

it('is null for a company it does not have', function (): void {
    expect(app(CompanyProfile::class)->forCui('404'))->toBeNull();
});

/** A company in Sector 1, principal CAEN 4110 (Rev.2), authorised for 6820 (Rev.2) and 4120 (Rev.3). */
function exempluImpex(): void
{
    $place = Kern\Companies\Models\PlaceName::create([
        'county_name' => 'Bucureşti', 'locality_name' => 'Bucureşti Sectorul 1', 'county_siruta_code' => 403, 'locality_siruta_code' => 179132,
    ]);
    Company::create([
        'cui' => '12345674', 'name' => 'EXEMPLU IMPEX S.R.L.', 'reg_com' => 'J40/1234/2020',
        'caen_code' => '4110', 'caen_revision' => 'rev2', 'place_name_id' => $place->id,
        'source' => 'onrc',
    ]);

    foreach ([['4110', '2'], ['6820', '2'], ['4120', '3'], ['0111', '0']] as [$code, $edition]) {
        CompanyCaen::create(['reg_com' => 'J40/1234/2020', 'caen_code' => $code, 'caen_version' => $edition, 'source' => 'caen_authorized']);
    }

    foreach ([['rev2', '4110', 'Dezvoltare (promovare) imobiliară'], ['rev2', '6820', 'Închirierea bunurilor imobiliare proprii'],
        ['rev3', '4120', 'Construcții de clădiri'], ['rev3', '4110', 'Rev.3 label not shown']] as [$revision, $code, $label]) {
        CaenCode::create(['revision' => $revision, 'code' => $code, 'kind' => 'class', 'label' => $label]);
    }

    TerritorialUnit::create(['siruta_code' => 403, 'name' => 'Municipiul București', 'kind' => 'county', 'county_plate' => 'B', 'region' => 'București-Ilfov']);
    TerritorialUnit::create(['siruta_code' => 179132, 'name' => 'Sector 1', 'kind' => 'sector', 'county_code' => 403, 'latitude' => '44.466700', 'longitude' => '26.083300']);
}

it('names every CAEN code it shows, in the edition it is in', function (): void {
    exempluImpex();

    $profile = app(CompanyProfile::class)->forCui('12345674');

    expect($profile->caenLabels)->toBe([
        'rev2:4110' => 'Dezvoltare (promovare) imobiliară',
        'rev2:6820' => 'Închirierea bunurilor imobiliare proprii',
        'rev3:4120' => 'Construcții de clădiri',
    ])
        // An edition outside the record (1998) is listed, without a revision or a label.
        ->and(collect($profile->authorizedCaen)->firstWhere('code', '0111')['revision'])->toBeNull();
});

it('places the company in its county and locality, from SIRUTA', function (): void {
    exempluImpex();

    $profile = app(CompanyProfile::class)->forCui('12345674');

    expect($profile->county?->county_plate)->toBe('B')
        ->and($profile->locality?->name)->toBe('Sector 1')
        ->and($profile->locality?->latitude)->toBe('44.466700');
});

it('reads a profile in the same number of queries however much the company has', function (): void {
    exempluImpex();
    // In the same place: a place costs the same three reads (it, its county, its locality) to any company.
    Company::create(['cui' => '200', 'name' => 'GOL SRL', 'place_name_id' => Company::query()->findOrFail('12345674')->place_name_id, 'source' => 'onrc']);

    $count = static function (string $cui): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        app(CompanyProfile::class)->forCui($cui);

        return count(DB::getQueryLog());
    };

    expect($count('12345674'))->toBe($count('200') + 3); // + its ONRC states, the authorised activities and their labels, once each
});
