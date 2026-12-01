<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\SourceRun;

function seedNordis(): void
{
    Company::query()->create([
        'cui' => '43314643', 'name' => 'NORDIS HERASTRAU S.R.L.', 'reg_com' => 'J40/15218/2020',
        'legal_form' => 'SRL', 'status' => 'active', 'status_label' => 'funcțiune',
        'caen_code' => '4110', 'caen_revision' => 'rev2', 'county_name' => 'Bucureşti',
        'locality_name' => 'Bucureşti Sectorul 1', 'source' => 'onrc',
    ]);

    SourceRun::query()->create([
        'source' => 'onrc', 'status' => 'success', 'rows_written' => 5, 'bytes' => 100,
        'resource_id' => 'rf', 'resource_modified_at' => Carbon::parse('2026-05-06T00:00:00'),
        'evidence_key' => 'datagov/onrc/rf/OD_FIRME.csv', 'started_at' => Carbon::now(), 'finished_at' => Carbon::now(),
    ]);
}

it('reports ingestion status with per-source state and table counts', function (): void {
    seedNordis();

    $this->getJson('/api/companies/status')
        ->assertOk()
        ->assertJsonPath('sources.0.source', 'onrc')
        ->assertJsonPath('sources.0.last_status', 'success')
        ->assertJsonPath('sources.0.rows_last_success', 5)
        ->assertJsonPath('sources.0.evidence_key', 'datagov/onrc/rf/OD_FIRME.csv')
        ->assertJsonPath('tables.companies', 1);
});

it('reports a source run history, and 404s an unknown source', function (): void {
    seedNordis();

    $this->getJson('/api/companies/status/onrc')
        ->assertOk()
        ->assertJsonPath('source', 'onrc')
        ->assertJsonPath('runs.0.status', 'success');

    $this->getJson('/api/companies/status/not-a-source')->assertStatus(404);
});

it('returns a company profile by CUI', function (): void {
    seedNordis();

    $this->getJson('/api/companies/43314643')
        ->assertOk()
        ->assertJsonPath('company.cui', '43314643')
        ->assertJsonPath('company.name', 'NORDIS HERASTRAU S.R.L.')
        ->assertJsonPath('company.status', 'active')
        ->assertJsonPath('court_cases_count', 0);

    $this->getJson('/api/companies/99999999')->assertStatus(404);
});

it('searches by name and filters by CAEN', function (): void {
    seedNordis();

    $this->getJson('/api/companies?q=NORDIS')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.cui', '43314643');

    $this->getJson('/api/companies?caen=4110')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->getJson('/api/companies?caen=9999')->assertJsonCount(0, 'data');

    $this->getJson('/api/companies')->assertStatus(422);
});
