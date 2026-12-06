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

    // ANAF's answer itself is not kept: it carries addresses and telephones, and a sole trader's name.
    expect(Storage::disk('companies-test')->allFiles())->toBe([]);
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
        'inactive' => false, 'efactura' => false, 'checked_at' => Carbon::now()->subDays(61), 'source' => 'anaf',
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
            'telefon' => '0700000000', 'data_inreg_Reg_RO_e_Factura' => '2024-01-01', 'statusRO_e_Factura' => true,
            'forma_organizare' => 'PERSOANA JURIDICA',
        ],
        'inregistrare_scop_Tva' => ['scpTVA' => true],
        'adresa_sediu_social' => [
            'sdenumire_Judet' => 'MUNICIPIUL BUCUREŞTI', 'sdenumire_Localitate' => 'Sector 1 Mun. Bucureşti',
            'sdenumire_Strada' => 'Şos. Nordului', 'snumar_Strada' => '7-9', 'sdetalii_Adresa' => 'Etaj 2',
            'scod_Postal' => '014104',
        ],
    ]], 'notFound' => []], JSON_THROW_ON_ERROR);

    app()->instance(HttpFetcher::class, fakeAnaf($body));

    // 4110 only in Rev.2's nomenclature, and no ONRC list held: Rev.2 (the full rule is PrincipalCaenTest's).
    Kern\Companies\Models\CaenCode::query()->create(['revision' => 'rev2', 'code' => '4110', 'kind' => 'class', 'label' => 'Dezvoltare (promovare) imobiliară']);
    app(RefreshTaxStatus::class)->refresh('43314643');

    $company = Company::query()->withStatus()->where('cui', '43314643')->sole();

    expect($company->name)->toBe('NORDIS HERASTRAU S.R.L.')
        ->and($company->reg_com)->toBe('J40/15218/2020')
        ->and($company->caen_code)->toBe('4110')
        ->and($company->caen_revision)->toBe(CaenRevision::Rev2)
        ->and($company->status)->toBe(CompanyStatus::Active)              // ANAF's word: ONRC holds no state for it
        ->and($company->source)->toBe('anaf')
        ->and($company->place?->county_name)->toBe('MUNICIPIUL BUCUREŞTI')
        ->and($company->place?->locality_name)->toBe('Sector 1 Mun. Bucureşti')
        ->and($company->address)->toBe('Şos. Nordului, nr. 7-9, Etaj 2')
        ->and($company->postal_code)->toBe('014104')
        ->and(json_encode($company->getAttributes(), JSON_THROW_ON_ERROR))->not->toContain('0700000000');   // never the phone

    expect(CompanyTaxStatus::query()->findOrFail('43314643')->efactura_since?->toDateString())->toBe('2024-01-01');
});

it('keeps no address for a sole trader — their office is usually their home', function (): void {
    Storage::fake('companies-test');

    app()->instance(HttpFetcher::class, fakeAnaf(json_encode(['found' => [[
        'date_generale' => ['cui' => 30000001, 'denumire' => 'POPESCU ION PFA', 'forma_organizare' => 'PERSOANA FIZICA', 'stare_inregistrare' => 'INREGISTRAT'],
        'adresa_sediu_social' => ['sdenumire_Judet' => 'CLUJ', 'sdenumire_Localitate' => 'Cluj-Napoca', 'sdenumire_Strada' => 'Str. Acasă', 'snumar_Strada' => '1', 'scod_Postal' => '400001'],
    ]], 'notFound' => []], JSON_THROW_ON_ERROR)));

    app(RefreshTaxStatus::class)->refresh('30000001');

    $company = Company::query()->where('cui', '30000001')->sole();

    expect($company->address)->toBeNull()
        ->and($company->place_name_id)->toBeNull()
        ->and($company->postal_code)->toBeNull();
});

it('reads ANAF\'s radiation as radiated, as the ONRC import does', function (): void {
    Storage::fake('companies-test');

    app()->instance(HttpFetcher::class, fakeAnaf(json_encode(['found' => [[
        'date_generale' => ['cui' => 50189039, 'denumire' => '1 JHMP S.R.L.', 'stare_inregistrare' => 'RADIERE din data 03.03.2025'],
    ]], 'notFound' => []], JSON_THROW_ON_ERROR)));

    app(RefreshTaxStatus::class)->refresh('50189039');

    expect(CompanyTaxStatus::query()->findOrFail('50189039')->registration_status)->toBe(CompanyStatus::Radiated)
        ->and(Company::query()->withStatus()->where('cui', '50189039')->sole()->status)->toBe(CompanyStatus::Radiated);
});

it('leaves an existing company\'s name and standing to its own source, refreshing only the CAEN', function (): void {
    Storage::fake('companies-test');
    Company::query()->create([
        'cui' => '43314643', 'name' => 'NORDIS HERASTRAU S.R.L. (ONRC)', 'reg_com' => 'J40/15218/2020',
        'caen_code' => '6820', 'caen_revision' => 'rev2', 'source' => 'onrc', 'address' => 'Str. ONRC, nr. 1',
    ]);
    holdsState('J40/15218/2020', CompanyStatus::Dissolving, 1049, 'dizolvare');

    app()->instance(HttpFetcher::class, fakeAnaf(json_encode(['found' => [[
        'date_generale' => ['cui' => 43314643, 'denumire' => 'OTHER NAME', 'cod_CAEN' => '4110', 'stare_inregistrare' => 'INREGISTRAT'],
        'adresa_sediu_social' => ['sdenumire_Strada' => 'Str. ANAF', 'snumar_Strada' => '2'],
    ]], 'notFound' => []], JSON_THROW_ON_ERROR)));

    app(RefreshTaxStatus::class)->refresh('43314643');

    $company = Company::query()->withStatus()->where('cui', '43314643')->sole();

    expect($company->name)->toBe('NORDIS HERASTRAU S.R.L. (ONRC)')
        ->and($company->status)->toBe(CompanyStatus::Dissolving)          // ONRC's states win over ANAF's word
        ->and($company->source)->toBe('onrc')
        ->and($company->address)->toBe('Str. ONRC, nr. 1')
        ->and($company->caen_code)->toBe('4110');
});

it('fails on a 200 answer that is not JSON — ANAF\'s maintenance page — writing nothing', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, fakeAnaf('<html><body>Serviciu indisponibil</body></html>'));

    expect(fn () => app(RefreshTaxStatus::class)->refresh('24749102'))->toThrow(RuntimeException::class, 'other than its JSON')
        ->and(CompanyTaxStatus::query()->count())->toBe(0)
        ->and(Storage::disk('companies-test')->allFiles())->toBe([]);
});

it('remembers a CUI ANAF does not find, and does not ask again while that is current', function (): void {
    Storage::fake('companies-test');
    $fetcher = fakeAnaf(json_encode(['found' => [], 'notFound' => [999]], JSON_THROW_ON_ERROR));
    app()->instance(HttpFetcher::class, $fetcher);

    $refresh = app(RefreshTaxStatus::class);

    expect($refresh->refresh('999'))->toBeNull()
        ->and($refresh->refreshIfStale('999'))->toBeNull()
        ->and($fetcher->calls)->toBe(1);

    $row = CompanyTaxStatus::query()->sole();

    expect($row->found)->toBeFalse()
        ->and($row->vat_payer)->toBeNull()
        ->and($row->checked_at)->not->toBeNull();
});
