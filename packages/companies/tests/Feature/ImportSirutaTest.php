<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Enums\TerritorialKind;
use Kern\Companies\Http\FetchResponse;
use Kern\Companies\Models\TerritorialUnit;
use Kern\Companies\Sources\Siruta\ImportSiruta;

function sirutaCsv(): string
{
    $header = ['SIRUTA', 'DENLOC', 'CODP', 'JUD', 'SIRSUP', 'TIP', 'NIV', 'MED', 'REGIUNE', 'FSJ', 'NUTS', 'LAU'];
    $rows = [
        ['10', 'JUDEŢUL ALBA', '0', '1', '1', '40', '1', '0', '7', '1', 'RO121', ''],
        ['1017', 'MUNICIPIUL ALBA IULIA', '0', '1', '10', '1', '2', '1', '7', '1', 'RO121', 'RO_1017'],
        ['1026', 'ALBA IULIA', '510005', '1', '1017', '9', '3', '1', '7', '1', 'RO121', ''],
    ];

    return implode(';', $header) . "\n" . implode("\n", array_map(static fn (array $r): string => implode(';', $r), $rows)) . "\n";
}

function sirutaFetcher(): HttpFetcher
{
    return new class () implements HttpFetcher {
        public function get(string $url, array $headers = []): FetchResponse
        {
            return new FetchResponse(200, json_encode(['result' => ['results' => [[
                'id' => 'ds-siruta', 'title' => 'SIRUTA 2026', 'metadata_modified' => '2026-08-11T00:00:00',
                'resources' => [
                    ['id' => 'rs', 'format' => 'CSV', 'url' => 'https://data.gov.ro/d/x/resource/rs/download/siruta.csv', 'last_modified' => '2026-08-11T00:00:00', 'size' => 10],
                ],
            ]]]], JSON_THROW_ON_ERROR));
        }

        public function post(string $url, string $body, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function download(string $url, string $destPath, array $headers = []): FetchResponse
        {
            file_put_contents($destPath, sirutaCsv());

            return new FetchResponse(200, '');
        }
    };
}

it('imports the official SIRUTA file, reducing TIP to a kind and naming each place\'s county', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, sirutaFetcher());

    $run = app(ImportSiruta::class)->import();

    expect($run->rows_written)->toBe(3)
        ->and(TerritorialUnit::query()->count())->toBe(3);

    $county = TerritorialUnit::query()->find(10);
    $municipality = TerritorialUnit::query()->find(1017);
    $locality = TerritorialUnit::query()->find(1026);

    expect($county->kind)->toBe(TerritorialKind::County)
        ->and($county->name)->toBe('JUDEŢUL ALBA')
        ->and($municipality->kind)->toBe(TerritorialKind::Municipality)
        ->and($municipality->county_name)->toBe('JUDEŢUL ALBA')
        ->and($municipality->county_code)->toBe(1)
        ->and($locality->kind)->toBe(TerritorialKind::Village)
        ->and($locality->parent_code)->toBe(1017)
        ->and($locality->county_name)->toBe('JUDEŢUL ALBA');
});
