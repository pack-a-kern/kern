<?php

declare(strict_types=1);

use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Http\FetchResponse;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyCase;

it('lists nothing until the portal is asked, then asks it once however often the page asks', function (): void {
    Company::query()->create(['cui' => '12345678', 'name' => 'EXEMPLU HERASTRAU SRL', 'source' => 'onrc']);
    $portal = fakePortal(portalXml());
    app()->instance(HttpFetcher::class, $portal);

    $this->getJson('/api/companies/12345678/cases')
        ->assertOk()
        ->assertJsonPath('checked_at', null)
        ->assertJsonCount(0, 'data');

    $cases = collect($this->postJson('/api/companies/RO12345678/cases')->assertOk()->json('data'))->keyBy('case_number');

    expect($cases)->toHaveCount(2)
        ->and($cases['4443/3/2024']['company_role'])->toBe('Debitor')
        ->and($cases['4443/3/2024'])->not->toHaveKey('parties');

    $this->postJson('/api/companies/12345678/cases')->assertOk()->assertJsonCount(2, 'data');

    expect($portal->calls)->toBe(1)
        ->and($this->getJson('/api/companies/12345678/cases')->json('checked_at'))->not->toBeNull();
});

it('gives the mark back when the portal fails, so the next visitor may try again', function (): void {
    Company::query()->create(['cui' => '12345678', 'name' => 'EXEMPLU HERASTRAU SRL', 'source' => 'onrc']);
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
