<?php

declare(strict_types=1);

use Kern\Companies\Enums\CompanyStatus;
use Kern\Companies\Models\Company;

/**
 * The company search as a list (ADR 0032): by place as well as by name and activity, a page at a time, and whether
 * another follows. Four companies in Braşov — two active, one struck out, one with no standing — and one in Bucharest.
 */
function brasovCompanies(): void
{
    sirutaSlice();
    $brasov = placeId('BRAŞOV', 'BRAŞOV');
    $bucharest = placeId('Bucureşti', 'Bucureşti Sectorul 1');

    foreach ([
        ['1', 'ALFA BRASOV SRL', 'J08/1/2020', $brasov, CompanyStatus::Active],
        ['2', 'BETA BRASOV SRL', 'J08/2/2020', $brasov, CompanyStatus::Active],
        ['3', 'GAMA BRASOV SRL', 'J08/3/2020', $brasov, CompanyStatus::Radiated],
        ['4', 'DELTA BRASOV SRL', 'J08/4/2020', $brasov, null],
        ['5', 'ALFA BUCURESTI SRL', 'J40/5/2020', $bucharest, CompanyStatus::Active],
    ] as [$cui, $name, $regCom, $place, $status]) {
        Company::query()->create(['cui' => $cui, 'name' => $name, 'reg_com' => $regCom, 'place_name_id' => $place, 'source' => 'onrc']);

        if ($status !== null) {
            holdsState($regCom, $status, $status === CompanyStatus::Active ? 1048 : 1049, $status->value);
        }
    }
}

it('lists a county\'s companies, ten a page by default, saying whether another follows', function (): void {
    brasovCompanies();

    $this->getJson('/api/companies?county=83&per_page=3')
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.cui', '1')
        ->assertJsonPath('meta', ['page' => 1, 'per_page' => 3, 'has_more' => true]);

    $this->getJson('/api/companies?county=83&per_page=3&page=2')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.cui', '4')
        ->assertJsonPath('meta.has_more', false);

    $this->getJson('/api/companies?county=83')->assertOk()->assertJsonPath('meta.per_page', 10)->assertJsonCount(4, 'data');
});

it('narrows by locality and name together, each with its standing', function (): void {
    brasovCompanies();

    $this->getJson('/api/companies?q=alfa')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/companies?q=alfa&locality=40198')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.cui', '1');
    $this->getJson('/api/companies?county=83&per_page=4')->assertOk()
        ->assertJsonPath('data.0.status', 'active')
        ->assertJsonPath('data.2.status', 'radiated')
        ->assertJsonPath('data.3.status', 'unknown');
});

it('refuses a search that names nothing to start from, or a page past reading', function (string $query): void {
    brasovCompanies();

    $this->getJson("/api/companies?{$query}")->assertUnprocessable();
})->with([
    'nothing at all' => [''],
    'a CAEN code that is not one' => ['caen=62a1'],
    'a page too far' => ['county=83&page=51'],
    'too many a page' => ['county=83&per_page=1000'],
    'a county that is not a number' => ['county=Arad'],
]);

it('finds a CPV code written without its check digit', function (): void {
    procurementWorld();

    $this->getJson('/api/companies/procurement/summary?cpv=45000000')->assertOk()->assertJsonPath('total', 1);
    $this->getJson('/api/companies/procurement/summary?cpv=45000000-7')->assertOk()->assertJsonPath('total', 1);
    $this->getJson('/api/companies/procurement/summary?cpv=4500000')->assertUnprocessable();
});
