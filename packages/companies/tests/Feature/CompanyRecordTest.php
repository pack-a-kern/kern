<?php

declare(strict_types=1);

use Kern\Companies\Enums\CaenRevision;
use Kern\Companies\Enums\CompanyStatus;
use Kern\Companies\Enums\TerritorialKind;
use Kern\Companies\Models\CaenCode;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\TerritorialUnit;

it('migrates and places a company in its locality, by SIRUTA code', function (): void {
    $county = TerritorialUnit::create([
        'siruta_code' => 10, 'name' => 'Example County', 'kind' => TerritorialKind::County,
        'county_code' => 10, 'county_name' => 'Example County', 'county_plate' => 'EX',
    ]);
    $locality = TerritorialUnit::create([
        'siruta_code' => 1011, 'name' => 'Example City', 'kind' => TerritorialKind::Municipality,
        'parent_code' => 10, 'county_code' => 10, 'county_name' => 'Example County', 'county_plate' => 'EX',
        'latitude' => '45.123456', 'longitude' => '25.654321',
    ]);

    $company = Company::create([
        'cui' => '12345678',
        'reg_com' => 'J10/100/2020',
        'name' => 'Example Construct SRL',
        'legal_form' => 'SRL',
        'status' => CompanyStatus::Active,
        'status_label' => 'înregistrată',
        'caen_code' => '4120',
        'caen_revision' => CaenRevision::Rev3,
        'county_siruta_code' => 10,
        'locality_siruta_code' => 1011,
        'county_name' => 'Example County',
        'locality_name' => 'Example City',
        'source' => 'onrc',
    ]);

    $fresh = Company::query()->where('cui', '12345678')->sole();

    expect($fresh->status)->toBe(CompanyStatus::Active)
        ->and($fresh->status->isLive())->toBeTrue()
        ->and($fresh->caen_revision)->toBe(CaenRevision::Rev3)
        ->and($fresh->locality->is($locality))->toBeTrue()
        ->and($fresh->county->is($county))->toBeTrue()
        ->and($fresh->locality->latitude)->toBe('45.123456')
        ->and($locality->parent->is($county))->toBeTrue()
        ->and($county->companies()->count())->toBe(0)
        ->and($locality->companies()->first()->is($company))->toBeTrue();
});

it('keeps a company CUI unique', function (): void {
    $make = fn (): Company => Company::create([
        'cui' => '87654321', 'name' => 'Example Trade SRL', 'status' => CompanyStatus::Active, 'source' => 'onrc',
    ]);

    $make();

    expect($make)->toThrow(Illuminate\Database\QueryException::class);
});

it('tells the two CAEN revisions apart by the pair, not the code alone', function (): void {
    CaenCode::create(['revision' => CaenRevision::Rev2, 'code' => '4941', 'kind' => 'class', 'label' => 'Transporturi rutiere de mărfuri']);
    CaenCode::create(['revision' => CaenRevision::Rev3, 'code' => '4941', 'kind' => 'class', 'label' => 'Transporturi rutiere de mărfuri']);

    expect(CaenCode::query()->where('code', '4941')->count())->toBe(2)
        ->and(CaenCode::query()->where('revision', CaenRevision::Rev3->value)->where('code', '4941')->sole()->label)
        ->toBe('Transporturi rutiere de mărfuri');
});
