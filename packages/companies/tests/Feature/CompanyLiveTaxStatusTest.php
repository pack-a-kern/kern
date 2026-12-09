<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Http\FetchResponse;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyTaxStatus;

/** A fetcher answering ANAF's POST with one response (or failing), counting the calls. */
function fakeAnafLive(?FetchResponse $answer): HttpFetcher
{
    $fetcher = new class ($answer) implements HttpFetcher {
        public int $calls = 0;

        public function __construct(private ?FetchResponse $answer)
        {
        }

        public function get(string $url, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function post(string $url, string $body, array $headers = []): FetchResponse
        {
            $this->calls++;

            return $this->answer ?? throw new RuntimeException('connection refused');
        }

        public function download(string $url, string $destPath, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }
    };

    app()->instance(HttpFetcher::class, $fetcher);

    return $fetcher;
}

function anafVatPayer(string $cui, string $registration = 'INREGISTRAT din data 01.06.2019'): FetchResponse
{
    return new FetchResponse(200, json_encode([
        'cod' => 200,
        'message' => 'SUCCESS',
        'found' => [[
            'date_generale' => ['cui' => (int) $cui, 'denumire' => 'EXEMPLU SRL', 'statusRO_e_Factura' => true, 'stare_inregistrare' => $registration],
            'inregistrare_scop_Tva' => ['scpTVA' => true, 'perioade_TVA' => [['data_inceput_ScpTVA' => '2019-06-01']]],
            'inregistrare_RTVAI' => ['statusTvaIncasare' => false],
            'inregistrare_SplitTVA' => ['statusSplitTVA' => false],
            'stare_inactiv' => ['statusInactivi' => false],
        ]],
        'notFound' => [],
    ], JSON_THROW_ON_ERROR));
}

beforeEach(function (): void {
    config()->set('companies.anaf.live', true);
    Company::query()->create(['cui' => '16054368', 'name' => 'EXEMPLU SRL', 'source' => 'onrc']);
});

it('checks a company with ANAF when it is opened and its standing was never checked', function (): void {
    $fetcher = fakeAnafLive(anafVatPayer('16054368'));

    $this->getJson('/api/companies/RO16054368')
        ->assertOk()
        ->assertJsonPath('tax_status.found', true)
        ->assertJsonPath('tax_status.vat_payer', true)
        ->assertJsonPath('tax_status.registration_status', 'active');

    expect($fetcher->calls)->toBe(1);
});

it('checks again only once the snapshot is past its life', function (): void {
    $fetcher = fakeAnafLive(anafVatPayer('16054368'));
    $this->getJson('/api/companies/16054368')->assertOk();

    Carbon::setTestNow(Carbon::now()->addDays(10));
    $this->getJson('/api/companies/16054368')->assertOk();
    expect($fetcher->calls)->toBe(1);

    Carbon::setTestNow(Carbon::now()->addDays(60));
    $this->getJson('/api/companies/16054368')->assertOk();
    expect($fetcher->calls)->toBe(2);

    Carbon::setTestNow();
});

it('answers with what is held when ANAF fails', function (): void {
    CompanyTaxStatus::query()->create([
        'cui' => '16054368', 'found' => true, 'vat_payer' => false, 'checked_at' => Carbon::now()->subYear(), 'source' => 'anaf',
    ]);
    $fetcher = fakeAnafLive(null);

    $this->getJson('/api/companies/16054368')
        ->assertOk()
        ->assertJsonPath('tax_status.vat_payer', false);

    expect($fetcher->calls)->toBe(1);
});

it('asks nothing while live checks are off', function (): void {
    config()->set('companies.anaf.live', false);
    $fetcher = fakeAnafLive(anafVatPayer('16054368'));

    $this->getJson('/api/companies/16054368')->assertOk()->assertJsonPath('tax_status', null);

    expect($fetcher->calls)->toBe(0);
});

it('tells a company ANAF has struck off, whatever its inactivity flag says', function (): void {
    fakeAnafLive(anafVatPayer('16054368', 'RADIERE din data 24.09.2025'));

    $this->getJson('/api/companies/16054368')
        ->assertOk()
        ->assertJsonPath('tax_status.inactive', false)
        ->assertJsonPath('tax_status.registration_status', 'radiated');
});

it('asks ANAF nothing, and writes nothing, for a CUI the record does not hold', function (): void {
    $fetcher = fakeAnafLive(anafVatPayer('12345674'));

    $this->getJson('/api/companies/12345674')->assertNotFound();

    expect($fetcher->calls)->toBe(0)
        ->and(Kern\Companies\Models\CompanyTaxStatus::query()->count())->toBe(0)
        ->and(Company::query()->count())->toBe(1);
});
