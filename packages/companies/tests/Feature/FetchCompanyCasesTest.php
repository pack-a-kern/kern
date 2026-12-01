<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Http\FetchResponse;
use Kern\Companies\Models\CompanyCase;
use Kern\Companies\Sources\Portal\FetchCompanyCases;

function fakePortal(string $body): HttpFetcher
{
    return new class ($body) implements HttpFetcher {
        public int $calls = 0;

        public function __construct(private string $body)
        {
        }

        public function get(string $url, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function download(string $url, string $destPath, array $headers = []): FetchResponse
        {
            file_put_contents($destPath, $this->body);

            return new FetchResponse(200, '');
        }

        public function post(string $url, string $body, array $headers = []): FetchResponse
        {
            $this->calls++;

            return new FetchResponse(200, $this->body);
        }
    };
}

it('fetches, stores and attributes a company court cases without keeping party names', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, fakePortal(portalXml()));

    $kept = app(FetchCompanyCases::class)->fetch('12345678', 'EXEMPLU HERASTRAU SRL');

    expect($kept)->toBe(2)
        ->and(CompanyCase::query()->count())->toBe(2);

    $case = CompanyCase::query()->where('case_number', '4443/3/2024')->sole();

    expect($case->cui)->toBe('12345678')
        ->and($case->company_role)->toBe('Debitor')
        ->and($case->party_count)->toBe(2)
        ->and($case->source)->toBe('portal');

    Storage::disk('companies-test')->assertExists('companies/portal/12345678.xml');
});

it('re-fetches a company without duplicating its cases', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, fakePortal(portalXml()));

    $fetch = app(FetchCompanyCases::class);
    $fetch->fetch('12345678', 'EXEMPLU HERASTRAU SRL');
    $fetch->fetch('12345678', 'EXEMPLU HERASTRAU SRL');

    expect(CompanyCase::query()->count())->toBe(2);
});
