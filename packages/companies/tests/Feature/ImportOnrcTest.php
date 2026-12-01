<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Enums\CompanyStatus;
use Kern\Companies\Http\FetchResponse;
use Kern\Companies\Models\Company;
use Kern\Companies\Sources\Onrc\ImportCompanies;
use Kern\Companies\Sources\Onrc\ImportCompanyStatus;

function onrcFirmeCsv(): string
{
    $header = ['DENUMIRE', 'CUI', 'COD_INMATRICULARE', 'DATA_INMATRICULARE', 'EUID', 'FORMA_JURIDICA',
        'ADR_TARA', 'ADR_LOCALITATE', 'ADR_JUDET', 'ADR_DEN_STRADA', 'ADR_DEN_NR_STRADA', 'ADR_BLOC',
        'ADR_SCARA', 'ADR_ETAJ', 'ADR_APARTAMENT', 'ADR_COD_POSTAL', 'ADR_SECTOR', 'ADR_COMPLETARE'];

    $rows = [
        ['NORDIS HERASTRAU S.R.L.', '43314643', 'J40/15218/2020', '11/11/2020', 'ROONRC.J40/15218/2020', 'SRL',
            'România', 'Bucureşti Sectorul 1', 'Bucureşti', 'Bld. Aviatorilor', '41', '', '', '3', '', '011853', '1', 'CAM. 8'],
        // A sole trader with no fiscal code — CUI 0 — must be skipped.
        ['FLORIAN I.LUIZA PF', '0', 'F40/35/1991', '22/02/1991', 'ROONRC.F40/35/1991', 'PF',
            'România', 'Bucureşti Sectorul 3', 'Bucureşti', 'Sos. MIHAI BRAVU', '', '', '', '', '', '0', '3', ''],
        ['EXEMPLU SRL', '12345678', 'J12/100/2010', '05/03/2010', 'ROONRC.J12/100/2010', 'SRL',
            'România', 'Cluj-Napoca', 'Cluj', 'Str. Memorandumului', '28', '', '', '', '', '400114', '', ''],
    ];

    return implode('^', $header) . "\n" . implode("\n", array_map(static fn (array $r): string => implode('^', $r), $rows)) . "\n";
}

function onrcFetcher(): HttpFetcher
{
    return new class () implements HttpFetcher {
        public function get(string $url, array $headers = []): FetchResponse
        {
            // The real structure: the OD_* data and the N_* decoders are in two separate datasets, each
            // re-issued per snapshot. The status import must reach N_STARE_FIRMA in the nomenclature one.
            return new FetchResponse(200, json_encode(['result' => ['results' => [
                [
                    'id' => 'ds-firme', 'title' => 'Firme înregistrate la Registrul Comerțului', 'metadata_modified' => '2026-05-06T00:00:00',
                    'resources' => [
                        ['id' => 'rf', 'format' => 'CSV', 'url' => 'https://data.gov.ro/d/firme/resource/rf/download/OD_FIRME.csv', 'last_modified' => '2026-05-06T00:00:00', 'size' => 10],
                        ['id' => 'rs', 'format' => 'CSV', 'url' => 'https://data.gov.ro/d/firme/resource/rs/download/OD_STARE_FIRMA.csv', 'last_modified' => '2026-05-06T00:00:00', 'size' => 10],
                    ],
                ],
                [
                    'id' => 'ds-nom', 'title' => 'Nomenclatoare utilizate în decodificarea stării firmei', 'metadata_modified' => '2026-05-06T00:00:00',
                    'resources' => [
                        ['id' => 'rn', 'format' => 'CSV', 'url' => 'https://data.gov.ro/d/nom/resource/rn/download/N_STARE_FIRMA.csv', 'last_modified' => '2026-05-06T00:00:00', 'size' => 10],
                    ],
                ],
            ]]], JSON_THROW_ON_ERROR));
        }

        public function post(string $url, string $body, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function download(string $url, string $destPath, array $headers = []): FetchResponse
        {
            $body = match (true) {
                stripos($url, 'OD_FIRME') !== false => onrcFirmeCsv(),
                stripos($url, 'OD_STARE_FIRMA') !== false => "COD_INMATRICULARE^COD\nJ40/15218/2020^1048\nJ12/100/2010^1049\n",
                default => "COD^DENUMIRE\n1048^funcțiune\n1049^dizolvare\n",
            };
            file_put_contents($destPath, $body);

            return new FetchResponse(200, '');
        }
    };
}

it('imports the company base record from OD_FIRME, skipping sole traders with no CUI', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, onrcFetcher());

    $run = app(ImportCompanies::class)->import();

    expect($run->rows_written)->toBe(2)
        ->and(Company::query()->count())->toBe(2)
        ->and(Company::query()->where('cui', '0')->exists())->toBeFalse();

    $nordis = Company::query()->where('cui', '43314643')->sole();

    expect($nordis->name)->toBe('NORDIS HERASTRAU S.R.L.')
        ->and($nordis->reg_com)->toBe('J40/15218/2020')
        ->and($nordis->legal_form)->toBe('SRL')
        ->and($nordis->county_name)->toBe('Bucureşti')
        ->and($nordis->locality_name)->toBe('Bucureşti Sectorul 1')
        ->and($nordis->postal_code)->toBe('011853')
        ->and($nordis->registered_at->format('Y-m-d'))->toBe('2020-11-11')
        ->and($nordis->address)->toContain('Bld. Aviatorilor')
        ->and($nordis->status)->toBe(CompanyStatus::Unknown);     // the base import does not set standing
});

it('sets each company\'s standing from OD_STARE_FIRMA, decoded by N_STARE_FIRMA', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, onrcFetcher());

    app(ImportCompanies::class)->import();
    $run = app(ImportCompanyStatus::class)->import();

    expect($run->rows_written)->toBe(2);

    expect(Company::query()->where('cui', '43314643')->sole())
        ->status->toBe(CompanyStatus::Active)
        ->status_label->toBe('funcțiune');

    expect(Company::query()->where('cui', '12345678')->sole())
        ->status->toBe(CompanyStatus::Dissolving)
        ->status_label->toBe('dizolvare');
});
