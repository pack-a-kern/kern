<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Kern\Companies\Enums\CompanyStatus;
use Kern\Companies\Ingestion\CompanyStandings;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyState;
use Kern\Companies\Models\CompanyStateCode;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Tests\Support\OperatorGate;

function seedExempluImpex(): void
{
    Company::query()->create([
        'cui' => '12345674', 'name' => 'EXEMPLU IMPEX S.R.L.', 'reg_com' => 'J40/1234/2020',
        'legal_form' => 'SRL',
        'caen_code' => '4110', 'caen_revision' => 'rev2', 'source' => 'onrc',
    ]);

    SourceRun::query()->create([
        'source' => 'onrc', 'status' => 'success', 'rows_written' => 5, 'bytes' => 100,
        'resource_id' => 'rf', 'resource_modified_at' => Carbon::parse('2026-05-06T00:00:00'),
        'evidence_key' => 'datagov/onrc/rf/OD_FIRME.csv', 'started_at' => Carbon::now(), 'finished_at' => Carbon::now(),
    ]);
}

it('reports ingestion status with each source\'s latest runs and table counts', function (): void {
    seedExempluImpex();

    $this->getJson('/api/companies/status', [OperatorGate::HEADER => '1'])
        ->assertOk()
        ->assertJsonPath('sources.0.source', 'onrc')
        ->assertJsonPath('sources.0.latest.status', 'success')
        ->assertJsonPath('sources.0.latest.rows_written', 5)
        ->assertJsonPath('sources.0.latest.has_evidence', true)
        ->assertJsonPath('sources.0.last_success.status', 'success')
        ->assertJsonPath('tables.companies', 1);
});

it('streams the evidence copy of a run\'s file, found by the run, and 404s where none is kept', function (): void {
    Storage::fake('companies-test');
    seedExempluImpex();
    Storage::disk('companies-test')->put('companies/datagov/onrc/rf/OD_FIRME.csv', "CUI^DENUMIRE\n12345674^EXEMPLU\n");
    $run = SourceRun::query()->sole();

    $response = $this->get("/api/companies/status/runs/{$run->id}/evidence", [OperatorGate::HEADER => '1']);

    $response->assertOk()->assertDownload('OD_FIRME.csv');
    expect($response->streamedContent())->toBe("CUI^DENUMIRE\n12345674^EXEMPLU\n");

    $run->update(['evidence_key' => null]);
    $this->getJson("/api/companies/status/runs/{$run->id}/evidence", [OperatorGate::HEADER => '1'])->assertNotFound();
    $this->getJson('/api/companies/status/runs/' . Str::uuid() . '/evidence', [OperatorGate::HEADER => '1'])->assertNotFound();
});

it('lists the files a source keeps, by page, and refuses a source that does not exist', function (): void {
    seedExempluImpex();

    $this->getJson('/api/companies/status/sources/onrc/files?page=1', [OperatorGate::HEADER => '1'])
        ->assertOk()
        ->assertJsonPath('total', 1)
        ->assertJsonPath('files.0.has_evidence', true)
        ->assertJsonMissingPath('files.0.evidence_key');
    $this->getJson('/api/companies/status/sources/nothing/files', [OperatorGate::HEADER => '1'])->assertNotFound();
    $this->getJson('/api/companies/status/sources/onrc/files?page=0', [OperatorGate::HEADER => '1'])->assertUnprocessable();
});

it('returns a company profile by CUI, with every ONRC state it holds, its states before the mentions', function (): void {
    seedExempluImpex();
    CompanyState::query()->insert([
        ['code' => 1048, 'label' => 'funcțiune', 'status' => 'active', 'main' => true],
        ['code' => 2069, 'label' => 'sediu expirat', 'status' => 'unknown', 'main' => false],
    ]);
    CompanyStateCode::query()->insert([
        ['reg_com' => 'J40/1234/2020', 'code' => 2069],
        ['reg_com' => 'J40/1234/2020', 'code' => 1048],
    ]);
    app(CompanyStandings::class)->refreshAll();

    $this->getJson('/api/companies/12345674')
        ->assertOk()
        ->assertJsonPath('company.cui', '12345674')
        ->assertJsonPath('company.name', 'EXEMPLU IMPEX S.R.L.')
        ->assertJsonPath('company.status', 'active')
        ->assertJsonPath('company.missing_since', null)
        ->assertJsonPath('company.states', [
            ['code' => 1048, 'label' => 'funcțiune', 'main' => true],
            ['code' => 2069, 'label' => 'sediu expirat', 'main' => false],
        ])
        ->assertJsonPath('court_cases_count', 0);

    $this->getJson('/api/companies/99999999')->assertStatus(404);
});

it('searches by name and filters by CAEN', function (): void {
    seedExempluImpex();

    $this->getJson('/api/companies?q=EXEMPLU')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.cui', '12345674');

    $this->getJson('/api/companies?caen=4110')
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->getJson('/api/companies?caen=9999')->assertJsonCount(0, 'data');

    $this->getJson('/api/companies')->assertStatus(422);
});

it('returns CAEN names, the place from SIRUTA, and ANAF not knowing the CUI as found false', function (): void {
    seedExempluImpex();
    $place = Kern\Companies\Models\PlaceName::create(['county_name' => 'Bucureşti', 'locality_name' => 'Bucureşti Sectorul 1', 'county_siruta_code' => 403, 'locality_siruta_code' => 179132]);
    Company::query()->where('cui', '12345674')->update(['place_name_id' => $place->id]);
    Kern\Companies\Models\CaenCode::create(['revision' => 'rev2', 'code' => '4110', 'kind' => 'class', 'label' => 'Dezvoltare (promovare) imobiliară']);
    Kern\Companies\Models\CompanyCaen::create(['reg_com' => 'J40/1234/2020', 'caen_code' => '4110', 'caen_version' => '2', 'source' => 'caen_authorized']);
    Kern\Companies\Models\TerritorialUnit::create(['siruta_code' => 403, 'name' => 'Municipiul București', 'kind' => 'county', 'county_plate' => 'B']);
    Kern\Companies\Models\TerritorialUnit::create(['siruta_code' => 179132, 'name' => 'Sector 1', 'kind' => 'sector']);
    Kern\Companies\Models\CompanyTaxStatus::create(['cui' => '12345674', 'found' => false, 'checked_at' => Carbon::now(), 'source' => 'anaf']);

    $this->getJson('/api/companies/12345674')
        ->assertOk()
        ->assertJsonPath('company.caen_label', 'Dezvoltare (promovare) imobiliară')
        ->assertJsonPath('company.county.plate', 'B')
        ->assertJsonPath('company.locality.name', 'Sector 1')
        ->assertJsonPath('company.locality.latitude', null)
        ->assertJsonPath('authorized_caen.0', ['code' => '4110', 'revision' => 'rev2', 'label' => 'Dezvoltare (promovare) imobiliară'])
        ->assertJsonPath('tax_status.found', false)
        ->assertJsonPath('tax_status.vat_payer', null);
});

it('refuses a name search shorter than the configured minimum, before it reaches the database', function (): void {
    seedExempluImpex();

    $this->getJson('/api/companies?q=no')->assertStatus(422)->assertJsonValidationErrors('q');
    $this->getJson('/api/companies?q=nor')->assertOk();
});

it('answers malformed input with 422, never a server error', function (): void {
    $this->getJson('/api/companies?q[]=exemplu')->assertStatus(422);
    $this->getJson('/api/companies?q=nor%00dis')->assertStatus(422)->assertJsonValidationErrors('q');
    $this->getJson('/api/companies?q=nor%FF%FEdis')->assertStatus(422)->assertJsonValidationErrors('q');
    $this->getJson('/api/companies?caen=41x0')->assertStatus(422)->assertJsonValidationErrors('caen');
    $this->getJson('/api/companies?caen=4110&caen_revision=rev9')->assertStatus(422);
    $this->getJson('/api/companies/procurement?cpv[]=1')->assertStatus(422);
    $this->getJson('/api/companies/procurement?cpv=drop table')->assertStatus(422)->assertJsonValidationErrors('cpv');
});

it('does not take the status or procurement paths for a CUI, and accepts an RO-prefixed one', function (): void {
    seedExempluImpex();

    $this->getJson('/api/companies/RO12345674')->assertOk()->assertJsonPath('company.cui', '12345674');
    $this->getJson('/api/companies/status')->assertForbidden();   // the status route, behind its own check
});

it('gives the table sizes as the summary, the active companies among them, and nothing of the runs', function (): void {
    seedExempluImpex();
    // Never counted on a request: unknown until a refresh keeps it.
    $this->getJson('/api/companies/summary')->assertJsonPath('active_companies', null);

    holdsState('J40/1234/2020', CompanyStatus::Active);

    $this->getJson('/api/companies/summary')
        ->assertOk()
        ->assertJsonPath('tables.companies', 1)
        ->assertJsonPath('active_companies', 1)
        ->assertJsonPath('tables_estimated', false)
        ->assertJsonMissingPath('sources');
});

it('answers every year of accounts filed, oldest first, and the latest on its own', function (): void {
    seedExempluImpex();
    foreach ([2024 => 900, 2023 => 700] as $year => $turnover) {
        Kern\Companies\Models\CompanyFinancial::query()->create([
            'cui' => '12345674', 'fiscal_year' => $year, 'turnover_lei' => $turnover, 'net_loss_lei' => 10, 'equity_lei' => -5, 'source' => 'mf',
        ]);
    }

    $this->getJson('/api/companies/12345674')
        ->assertOk()
        ->assertJsonPath('financial_years.0.fiscal_year', 2023)
        ->assertJsonPath('financial_years.1.turnover_lei', 900)
        ->assertJsonPath('financial_years.1.equity_lei', -5)
        ->assertJsonPath('financials.fiscal_year', 2024);
});

it('counts the active companies again on its own, for a cache that lost the number', function (): void {
    seedExempluImpex();
    holdsState('J40/1234/2020', CompanyStatus::Active);
    Illuminate\Support\Facades\Cache::flush();

    $this->getJson('/api/companies/summary')->assertJsonPath('active_companies', null);
    $this->artisan('companies:refresh-standings', ['--count' => true])->assertSuccessful();
    $this->getJson('/api/companies/summary')->assertJsonPath('active_companies', 1);
});
