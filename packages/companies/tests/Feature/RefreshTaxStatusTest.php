<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Enums\CaenRevision;
use Kern\Companies\Enums\CompanyStatus;
use Kern\Companies\Http\FetchResponse;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyTaxStatus;
use Kern\Companies\Sources\Anaf\RefreshTaxStatus;

/** A fetcher answering every POST with one fixed body, counting the calls. */
function fakeAnaf(string $body): HttpFetcher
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

function anafFound(): string
{
    return json_encode([
        'cod' => 200,
        'message' => 'SUCCESS',
        'found' => [[
            'date_generale' => ['cui' => 24749102, 'statusRO_e_Factura' => true],
            'inregistrare_scop_Tva' => ['scpTVA' => true, 'perioade_TVA' => [['data_inceput_ScpTVA' => '2019-06-01']]],
            'inregistrare_RTVAI' => ['statusTvaIncasare' => false],
            'inregistrare_SplitTVA' => ['statusSplitTVA' => false],
            'stare_inactiv' => ['statusInactivi' => false],
        ]],
        'notFound' => [],
    ], JSON_THROW_ON_ERROR);
}

it('fetches and stores a tax-status snapshot with evidence', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, fakeAnaf(anafFound()));

    $status = app(RefreshTaxStatus::class)->refresh('24749102');

    expect($status)->not->toBeNull()
        ->and($status->vat_payer)->toBeTrue()
        ->and($status->efactura)->toBeTrue()
        ->and($status->source)->toBe('anaf');

    expect(Storage::disk('companies-test')->allFiles('companies/anaf/tva/24749102'))->not->toBeEmpty();
});

it('serves a fresh snapshot without calling ANAF again', function (): void {
    Storage::fake('companies-test');
    $fetcher = fakeAnaf(anafFound());
    app()->instance(HttpFetcher::class, $fetcher);

    $refresh = app(RefreshTaxStatus::class);
    $refresh->refresh('24749102');
    $refresh->refreshIfStale('24749102');

    expect($fetcher->calls)->toBe(1);
});

it('refetches a snapshot older than the configured life', function (): void {
    Storage::fake('companies-test');
    $fetcher = fakeAnaf(anafFound());
    app()->instance(HttpFetcher::class, $fetcher);

    CompanyTaxStatus::create([
        'cui' => '24749102', 'vat_payer' => false, 'cash_vat' => false, 'split_vat' => false,
        'inactive' => false, 'efactura' => false, 'checked_at' => Carbon::now()->subDays(30), 'source' => 'anaf',
    ]);

    $status = app(RefreshTaxStatus::class)->refreshIfStale('24749102');

    expect($fetcher->calls)->toBe(1)
        ->and($status->vat_payer)->toBeTrue();
});

it('enriches the company base record with ANAF identity and the principal CAEN', function (): void {
    Storage::fake('companies-test');

    $body = json_encode(['found' => [[
        'date_generale' => [
            'cui' => 43314643, 'denumire' => 'NORDIS HERASTRAU S.R.L.', 'nrRegCom' => 'J40/15218/2020',
            'cod_CAEN' => '4110', 'stare_inregistrare' => 'INREGISTRAT din data 11.11.2020',
        ],
        'inregistrare_scop_Tva' => ['scpTVA' => true],
    ]], 'notFound' => []], JSON_THROW_ON_ERROR);

    app()->instance(HttpFetcher::class, fakeAnaf($body));

    app(RefreshTaxStatus::class)->refresh('43314643');

    $company = Company::query()->where('cui', '43314643')->sole();

    expect($company->name)->toBe('NORDIS HERASTRAU S.R.L.')
        ->and($company->reg_com)->toBe('J40/15218/2020')
        ->and($company->caen_code)->toBe('4110')
        ->and($company->caen_revision)->toBe(CaenRevision::Rev2)
        ->and($company->status)->toBe(CompanyStatus::Active)
        ->and($company->source)->toBe('anaf');
});

it('degrades to no snapshot when a 200 answer is not JSON, keeping the raw body', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, fakeAnaf('<html><body>Serviciu indisponibil</body></html>'));

    $status = app(RefreshTaxStatus::class)->refresh('24749102');

    expect($status)->toBeNull()
        ->and(CompanyTaxStatus::query()->count())->toBe(0)
        ->and(Storage::disk('companies-test')->allFiles('companies/anaf/tva/24749102'))->not->toBeEmpty();
});

it('writes nothing when ANAF does not find the CUI', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, fakeAnaf(json_encode(['found' => [], 'notFound' => ['999']], JSON_THROW_ON_ERROR)));

    $status = app(RefreshTaxStatus::class)->refresh('999');

    expect($status)->toBeNull()
        ->and(CompanyTaxStatus::query()->count())->toBe(0);
});
