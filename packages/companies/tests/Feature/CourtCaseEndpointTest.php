<?php

declare(strict_types=1);

use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Http\FetchResponse;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyCase;

it('lists nothing until the portal is asked, then asks it once however often the page asks', function (): void {
    Company::query()->create(['cui' => '12345678', 'name' => 'EXEMPLU HERASTRAU SRL', 'legal_form' => 'SRL', 'source' => 'onrc']);
    $portal = fakePortal(portalXml());
    app()->instance(HttpFetcher::class, $portal);

    $this->getJson('/api/companies/12345678/cases')
        ->assertOk()
        ->assertJsonPath('checked_at', null)
        ->assertJsonPath('can_refresh', true)
        ->assertJsonCount(0, 'data');

    $cases = collect($this->postJson('/api/companies/RO12345678/cases')->assertOk()->json('data'))->keyBy('case_number');

    expect($cases)->toHaveCount(2)
        ->and($cases['4443/3/2024']['company_role'])->toBe('Debitor')
        ->and($cases['4443/3/2024']['institution_name'])->toBe('Tribunalul București')
        ->and($cases['4443/3/2024'])->not->toHaveKey('parties');

    $this->postJson('/api/companies/12345678/cases')->assertOk()->assertJsonCount(2, 'data');

    $after = $this->getJson('/api/companies/12345678/cases');

    expect($portal->calls)->toBe(1)
        ->and($after->json('checked_at'))->not->toBeNull()
        ->and($after->json('can_refresh'))->toBeFalse();
});

it('gives the mark back when the portal fails, so the next visitor may try again', function (): void {
    Company::query()->create(['cui' => '12345678', 'name' => 'EXEMPLU HERASTRAU SRL', 'legal_form' => 'SRL', 'source' => 'onrc']);
    $failing = new class () implements HttpFetcher {
        public int $calls = 0;

        public function get(string $url, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function download(string $url, string $destPath, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function post(string $url, string $body, array $headers = []): FetchResponse
        {
            $this->calls++;

            return new FetchResponse(503, '');
        }
    };
    app()->instance(HttpFetcher::class, $failing);

    $this->postJson('/api/companies/12345678/cases')->assertStatus(502);
    $this->postJson('/api/companies/12345678/cases')->assertStatus(502);

    expect($failing->calls)->toBe(2)
        ->and(CompanyCase::query()->count())->toBe(0);
});

it('asks the portal for no one it does not know', function (): void {
    $this->postJson('/api/companies/99999999/cases')->assertNotFound();
});

it('answers the cases a page at a time, with how many there are and when they were checked', function (): void {
    Company::query()->create(['cui' => '12345678', 'name' => 'EXEMPLU HERASTRAU SRL', 'legal_form' => 'SRL', 'source' => 'onrc']);
    foreach (range(1, 12) as $n) {
        CompanyCase::query()->create([
            'cui' => '12345678', 'case_number' => "{$n}/3/2024", 'party_count' => 2, 'source' => 'portal',
            'case_date' => now()->subDays($n),
        ]);
    }

    $first = $this->getJson('/api/companies/12345678/cases?per_page=5')->assertOk();
    $first->assertJsonCount(5, 'data')
        ->assertJsonPath('data.0.case_number', '1/3/2024')
        ->assertJsonPath('meta.total', 12)
        ->assertJsonPath('meta.has_more', true);
    // The mark is long gone (or never set here): the check is still told, from when the cases were written.
    expect($first->json('checked_at'))->not->toBeNull();

    $this->getJson('/api/companies/12345678/cases?per_page=5&page=3')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.1.case_number', '12/3/2024')
        ->assertJsonPath('meta.has_more', false);
});

it('turns down a page size past the most', function (): void {
    $this->getJson('/api/companies/12345678/cases?per_page=51')->assertStatus(422);
    $this->getJson('/api/companies/12345678/cases?page=0')->assertStatus(422);
});

it("never sends a sole trader's name to the portal, nor offers to", function (): void {
    $portal = fakePortal(portalXml());
    app()->instance(HttpFetcher::class, $portal);
    Company::query()->create(['cui' => '12345678', 'name' => 'POPESCU ION PFA', 'legal_form' => 'PFA', 'source' => 'onrc']);

    $this->getJson('/api/companies/12345678/cases')->assertOk()->assertJsonPath('can_refresh', false);
    $this->postJson('/api/companies/12345678/cases')->assertUnprocessable();

    expect($portal->calls)->toBe(0);
});

it('asks the portal no more than the installation allows a minute, whoever asks', function (): void {
    config(['companies.portal.lookups_per_minute' => 1]);
    app()->forgetInstance(Kern\Companies\Config\CompaniesConfig::class);
    app()->forgetInstance(Kern\Companies\Config\PortalConfig::class);
    $portal = fakePortal(portalXml());
    app()->instance(HttpFetcher::class, $portal);
    Company::query()->create(['cui' => '12345678', 'name' => 'EXEMPLU HERASTRAU SRL', 'legal_form' => 'SRL', 'source' => 'onrc']);
    Company::query()->create(['cui' => '87654321', 'name' => 'ALTA SRL', 'legal_form' => 'SRL', 'source' => 'onrc']);

    $this->postJson('/api/companies/12345678/cases')->assertOk();
    $this->postJson('/api/companies/87654321/cases')->assertStatus(429);
    $this->getJson('/api/companies/87654321/cases')->assertJsonPath('can_refresh', true);

    expect($portal->calls)->toBe(1);
});

it("never sends the name of a payer that reads as a person's business", function (): void {
    $portal = fakePortal(portalXml());
    app()->instance(HttpFetcher::class, $portal);
    Kern\Companies\Models\Payer::query()->create(['cui' => '12345678', 'name' => 'POPESCU ION PERSOANA FIZICA AUTORIZATA', 'source_run_id' => seapRun()]);

    $this->getJson('/api/companies/12345678/cases')->assertJsonPath('can_refresh', false);
    $this->postJson('/api/companies/12345678/cases')->assertUnprocessable();

    expect($portal->calls)->toBe(0);
});
