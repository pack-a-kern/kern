<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Http\FetchResponse;
use Kern\Companies\Models\CompanyProcurement;

function fakeRun(string $body): HttpFetcher
{
    return new class ($body) implements HttpFetcher {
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
            return new FetchResponse(200, $this->body);
        }
    };
}

function runPage(): string
{
    return json_encode([
        'total' => 1,
        'items' => [[
            'directAcquisitionId' => 'RUN1',
            'directAcquisitionName' => 'Test contract',
            'supplier' => 'RO12345678 EXEMPLU SRL',
            'contractingAuthority' => '4221306 PRIMARIA EXEMPLU',
            'cpvCode' => '30190000-7 - Office equipment',
            'estimatedValueRon' => 1000,
            'finalizationDate' => '2024-01-01T00:00:00+02:00',
        ]],
    ], JSON_THROW_ON_ERROR);
}

it('the watcher advances the enabled source', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, fakeRun(runPage()));

    $this->artisan('companies:run')->assertSuccessful();

    expect(CompanyProcurement::query()->count())->toBe(1);
});

it('--only runs just the named source', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, fakeRun(runPage()));

    $this->artisan('companies:run', ['--only' => 'elicitatie'])->assertSuccessful();

    expect(CompanyProcurement::query()->count())->toBe(1);
});

it('does nothing for a source that is not a scheduled runner', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, fakeRun(runPage()));

    $this->artisan('companies:run', ['--only' => 'anaf'])->assertSuccessful();

    expect(CompanyProcurement::query()->count())->toBe(0);
});

it('the watcher also advances a bulk source (SIRUTA)', function (): void {
    Storage::fake('companies-test');
    // sirutaFetcher() is defined in ImportSirutaTest and shared across the suite.
    app()->instance(HttpFetcher::class, sirutaFetcher());

    $this->artisan('companies:run', ['--only' => 'siruta'])->assertSuccessful();

    expect(\Kern\Companies\Models\TerritorialUnit::query()->count())->toBe(3);
});
