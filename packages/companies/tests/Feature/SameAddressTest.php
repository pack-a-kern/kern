<?php

declare(strict_types=1);

use Kern\Companies\Enums\CompanyStatus;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\PlaceName;

/** A company at an address in a place, with a standing written as an import would. */
function companyAt(string $cui, string $name, string $form, ?int $place, ?string $address, CompanyStatus $status = CompanyStatus::Active): void
{
    Company::query()->create([
        'cui' => $cui, 'name' => $name, 'legal_form' => $form, 'reg_com' => "J40/{$cui}/2020",
        'place_name_id' => $place, 'address' => $address, 'source' => 'onrc',
    ]);
    holdsState("J40/{$cui}/2020", $status, $status === CompanyStatus::Radiated ? 1084 : 1048, $status->value);
}

function aPlace(string $locality): int
{
    return PlaceName::query()->create(['county_name' => 'București', 'locality_name' => $locality])->id;
}

it('lists the other companies at the address, the active first, and no sole trader', function (): void {
    $here = aPlace('București Sectorul 1');
    $elsewhere = aPlace('București Sectorul 2');

    companyAt('100', 'EXEMPLU SRL', 'SRL', $here, 'EXEMPLU, sector 1');
    companyAt('200', 'ALFA SRL', 'SRL', $here, 'EXEMPLU, sector 1', CompanyStatus::Radiated);
    companyAt('300', 'BETA SA', 'SA', $here, 'EXEMPLU, sector 1');
    companyAt('400', 'POPESCU PFA', 'PFA', $here, 'EXEMPLU, sector 1');   // a home: never listed
    companyAt('500', 'GAMA SRL', 'SRL', $elsewhere, 'EXEMPLU, sector 1'); // the same text, another place
    companyAt('600', 'DELTA SRL', 'SRL', $here, 'ALTA, sector 1');

    $this->getJson('/api/companies/100')
        ->assertOk()
        ->assertJsonPath('same_address.total', 2)
        ->assertJsonPath('same_address.capped', false)
        ->assertJsonPath('same_address.data', [
            ['cui' => '300', 'name' => 'BETA SA', 'legal_form' => 'SA', 'status' => 'active'],
            ['cui' => '200', 'name' => 'ALFA SRL', 'legal_form' => 'SRL', 'status' => 'radiated'],
        ]);
});

it('looks up no neighbours for a sole trader, an address with no street, or none', function (): void {
    $here = aPlace('București Sectorul 1');

    companyAt('100', 'POPESCU PFA', 'PFA', $here, 'EXEMPLU, sector 1');
    companyAt('200', 'ALFA SRL', 'SRL', $here, 'EXEMPLU, sector 1');
    companyAt('300', 'BETA SRL', 'SRL', $here, 'sector 1');
    companyAt('400', 'GAMA SRL', 'SRL', $here, 'sector 1');
    companyAt('500', 'DELTA SRL', 'SRL', null, null);

    $this->getJson('/api/companies/100')->assertOk()->assertJsonPath('same_address', null);
    $this->getJson('/api/companies/300')->assertOk()->assertJsonPath('same_address', null);
    $this->getJson('/api/companies/500')->assertOk()->assertJsonPath('same_address', null);
    $this->getJson('/api/companies/200')->assertOk()->assertJsonPath('same_address.total', 0)->assertJsonPath('same_address.data', []);
});

it('carries the first five in the profile, and gives the rest a page at a time', function (): void {
    $here = aPlace('București Sectorul 1');

    companyAt('100', 'EXEMPLU SRL', 'SRL', $here, 'EXEMPLU, sector 1');
    foreach (range(1, 7) as $n) {
        companyAt((string) (200 + $n), "VECIN {$n} SRL", 'SRL', $here, 'EXEMPLU, sector 1');
    }

    $this->getJson('/api/companies/100')
        ->assertJsonPath('same_address.total', 7)
        ->assertJsonPath('same_address.has_more', true)
        ->assertJsonCount(5, 'same_address.data');

    $this->getJson('/api/companies/100/same-address?page=2&per_page=5')
        ->assertOk()
        ->assertJsonPath('meta', ['page' => 2, 'per_page' => 5, 'total' => 7, 'capped' => false, 'has_more' => false])
        ->assertJsonPath('data.*.cui', ['206', '207']);
});

it('refuses a page size past its bound, and answers nothing for an unknown CUI or a sole trader', function (): void {
    $here = aPlace('București Sectorul 1');
    companyAt('100', 'POPESCU PFA', 'PFA', $here, 'EXEMPLU, sector 1');

    $this->getJson('/api/companies/100/same-address?per_page=500')->assertUnprocessable();
    $this->getJson('/api/companies/999/same-address')->assertNotFound();
    $this->getJson('/api/companies/100/same-address')->assertOk()->assertJsonPath('meta', null)->assertJsonPath('data', []);
});

it('gives no address for a sole trader or a company whose form is not known, and lists neither', function (): void {
    $here = aPlace('București Sectorul 1');

    companyAt('100', 'EXEMPLU SRL', 'SRL', $here, 'EXEMPLU, sector 1');
    companyAt('200', 'POPESCU PFA', 'PFA', $here, 'EXEMPLU, sector 1');
    Company::query()->create(['cui' => '300', 'name' => 'FARA FORMA', 'place_name_id' => $here, 'address' => 'EXEMPLU, sector 1', 'source' => 'onrc']);
    companyAt('400', 'FORMA NECUNOSCUTA', 'N/A', $here, 'EXEMPLU, sector 1');

    $this->getJson('/api/companies/100')->assertJsonPath('company.address', 'EXEMPLU, sector 1')->assertJsonPath('same_address.total', 0);
    $this->getJson('/api/companies/200')->assertJsonPath('company.address', null)->assertJsonPath('company.postal_code', null);
    $this->getJson('/api/companies/300')->assertJsonPath('company.address', null)->assertJsonPath('same_address', null);
    $this->getJson('/api/companies/400')->assertJsonPath('company.address', null)->assertJsonPath('same_address', null);
});
