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

function ckanCatalogue(): string
{
    return json_encode(['result' => ['results' => [
        [
            'id' => 'ds-old', 'title' => 'Old', 'metadata_modified' => '2024-01-01T00:00:00',
            'resources' => [
                ['id' => 'r1', 'format' => 'CSV', 'url' => 'https://data.gov.ro/d/ds-old/resource/r1/download/a.csv', 'last_modified' => '2024-01-01T00:00:00', 'size' => 100],
            ],
        ],
        [
            'id' => 'ds-new', 'title' => 'New', 'metadata_modified' => '2026-08-01T00:00:00',
            'resources' => [
                ['id' => 'r2', 'format' => 'XLSX', 'url' => 'https://data.gov.ro/d/ds-new/resource/r2/download/b.xlsx', 'last_modified' => '2026-08-01T00:00:00', 'size' => 200],
                ['id' => 'r3', 'format' => 'CSV', 'url' => 'https://data.gov.ro/d/ds-new/resource/r3/download/c.csv', 'last_modified' => '2026-07-01T00:00:00', 'size' => 300],
            ],
        ],
    ]]], JSON_THROW_ON_ERROR);
}

function ckan(string $body): CkanClient
{
    return new CkanClient(fakeCkan($body), new DataGovConfig('https://data.gov.ro', 20, 1000));
}

it('picks the most-preferred format, newest first, across the returned datasets', function (): void {
    $ref = ckan(ckanCatalogue())->findResource('whatever', ['csv', 'xlsx']);

    expect($ref)->not->toBeNull()
        ->and($ref->resourceId)->toBe('r3')          // CSV beats XLSX; newer CSV beats older CSV
        ->and($ref->format)->toBe('csv')
        ->and($ref->fileName)->toBe('c.csv')
        ->and($ref->datasetId)->toBe('ds-new')
        ->and($ref->sizeBytes)->toBe(300);
});

it('honours the preference order when it names another format first', function (): void {
    $ref = ckan(ckanCatalogue())->findResource('whatever', ['xlsx', 'csv']);

    expect($ref->resourceId)->toBe('r2')
        ->and($ref->format)->toBe('xlsx');
});

it('returns null when no resource is in a preferred format', function (): void {
    $ref = ckan(ckanCatalogue())->findResource('whatever', ['ods']);

    expect($ref)->toBeNull();
});
