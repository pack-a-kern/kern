<?php

declare(strict_types=1);

use Kern\Companies\Config\DataGovConfig;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Http\FetchResponse;
use Kern\Companies\Sources\DataGov\CkanClient;

/** A fetcher that answers a GET with one fixed CKAN body. */
function fakeCkan(string $body): HttpFetcher
{
    return new class ($body) implements HttpFetcher {
        public function __construct(private string $body)
        {
        }

        public function get(string $url, array $headers = []): FetchResponse
        {
            return new FetchResponse(200, $this->body);
        }

        public function post(string $url, string $body, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function download(string $url, string $destPath, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }
    };
}

/**
 * A newer, unrelated dataset that merely matches the query by text (the real "Parcele … APIA" trap), and
 * the older dataset that actually carries the SIRUTA file.
 */
function ckanCatalogue(): string
{
    return json_encode(['result' => ['results' => [
        [
            'id' => 'ds-decoy', 'title' => 'Parcele de Referință 2026', 'metadata_modified' => '2026-11-20T00:00:00',
            'resources' => [
                ['id' => 'p1', 'format' => 'CSV', 'url' => 'https://data.gov.ro/d/ds-decoy/resource/p1/download/parcele.csv', 'last_modified' => '2026-11-20T00:00:00', 'size' => 10],
            ],
        ],
        [
            'id' => 'ds-siruta', 'title' => 'SIRUTA 2026', 'metadata_modified' => '2026-08-11T00:00:00',
            'resources' => [
                ['id' => 's1', 'format' => 'CSV', 'url' => 'https://data.gov.ro/d/ds-siruta/resource/s1/download/siruta_s1_2026.csv', 'last_modified' => '2026-08-11T00:00:00', 'size' => 900],
                ['id' => 's2', 'format' => 'XML', 'url' => 'https://data.gov.ro/d/ds-siruta/resource/s2/download/siruta.xml', 'last_modified' => '2026-08-11T00:00:00', 'size' => 900],
            ],
        ],
    ]]], JSON_THROW_ON_ERROR);
}

function ckan(string $body): CkanClient
{
    return new CkanClient(fakeCkan($body), new DataGovConfig('https://data.gov.ro', 20, 1000));
}

it('locates the dataset that actually carries the named file, past a newer decoy', function (): void {
    $found = ckan(ckanCatalogue())->locate('SIRUTA', 'siruta', ['csv']);

    expect($found)->not->toBeNull();
    [$dataset, $resource] = $found;

    expect($dataset->id)->toBe('ds-siruta')          // not the newer "Parcele" decoy
        ->and($resource->resourceId)->toBe('s1')
        ->and($resource->fileName)->toBe('siruta_s1_2026.csv')
        ->and($resource->format)->toBe('csv');
});

it('returns the matching datasets newest-first', function (): void {
    $datasets = ckan(ckanCatalogue())->datasets('SIRUTA');

    expect($datasets)->toHaveCount(2)
        ->and($datasets[0]->id)->toBe('ds-decoy')     // newest by modified
        ->and($datasets[1]->id)->toBe('ds-siruta');
});

it('returns null when no dataset carries the named file in a preferred format', function (): void {
    // siruta exists only as XML here; a CSV-only preference finds nothing.
    expect(ckan(ckanCatalogue())->locate('SIRUTA', 'siruta', ['ods']))->toBeNull();
});
