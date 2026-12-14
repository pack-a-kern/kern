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
 * A newer, unrelated dataset that merely matches the query by text (the real "Parcele … APIA" trap), the
 * older dataset that actually carries the SIRUTA file, and a newest one from another publisher that even
 * carries a file named "siruta" — which must never be read.
 */
function ckanCatalogue(): string
{
    return json_encode(['result' => ['results' => [
        [
            'id' => 'ds-impostor', 'title' => 'SIRUTA 2026 (copie)', 'metadata_modified' => '2026-12-01T00:00:00',
            'organization' => ['name' => 'mdrap'],
            'resources' => [
                ['id' => 'x1', 'format' => 'CSV', 'url' => 'https://data.gov.ro/d/ds-impostor/resource/x1/download/siruta_s1_2026.csv', 'last_modified' => '2026-12-01T00:00:00', 'size' => 10],
            ],
        ],
        [
            'id' => 'ds-decoy', 'title' => 'Parcele de Referință 2026', 'metadata_modified' => '2026-11-20T00:00:00',
            'organization' => ['name' => 'agentia-de-plati-si-interventie-pentru-agricultura'],
            'resources' => [
                ['id' => 'p1', 'format' => 'CSV', 'url' => 'https://data.gov.ro/d/ds-decoy/resource/p1/download/parcele.csv', 'last_modified' => '2026-11-20T00:00:00', 'size' => 10],
            ],
        ],
        [
            'id' => 'ds-siruta', 'title' => 'SIRUTA 2026', 'metadata_modified' => '2026-08-11T00:00:00',
            'organization' => ['name' => 'institutul-national-de-statistica'],
            'resources' => [
                ['id' => 's1', 'format' => 'CSV', 'url' => 'https://data.gov.ro/d/ds-siruta/resource/s1/download/siruta_s1_2026.csv', 'last_modified' => '2026-08-11T00:00:00', 'size' => 900],
                ['id' => 's2', 'format' => 'XML', 'url' => 'https://data.gov.ro/d/ds-siruta/resource/s2/download/siruta.xml', 'last_modified' => '2026-08-11T00:00:00', 'size' => 900],
            ],
        ],
    ]]], JSON_THROW_ON_ERROR);
}

function ckan(string $body): CkanClient
{
    return new CkanClient(fakeCkan($body), new DataGovConfig('https://data.gov.ro', 20, 1000, 10));
}

it('locates the dataset that actually carries the named file, past a newer decoy', function (): void {
    $found = ckan(ckanCatalogue())->locate('SIRUTA', 'siruta', ['csv'], ['institutul-national-de-statistica']);

    expect($found)->not->toBeNull();
    [$dataset, $resource] = $found;

    expect($dataset->id)->toBe('ds-siruta')          // not the newer "Parcele" decoy
        ->and($resource->resourceId)->toBe('s1')
        ->and($resource->fileName)->toBe('siruta_s1_2026.csv')
        ->and($resource->format)->toBe('csv');
});

it('never reads another publisher\'s dataset, however new, even one carrying a file of the right name', function (): void {
    // The impostor is newest and holds a siruta_s1_2026.csv; only INS is accepted.
    [$dataset] = ckan(ckanCatalogue())->locate('SIRUTA', 'siruta', ['csv'], ['institutul-national-de-statistica']);

    expect($dataset->id)->toBe('ds-siruta');

    // Several publishers may be accepted; a dataset with no publisher at all is not one of them.
    expect(array_map(static fn ($d): string => $d->id, ckan(ckanCatalogue())->datasets('SIRUTA', ['mdrap', 'institutul-national-de-statistica'])))
        ->toBe(['ds-impostor', 'ds-siruta']);
});

it('returns the matching datasets newest-first', function (): void {
    $datasets = ckan(ckanCatalogue())->datasets('SIRUTA', ['agentia-de-plati-si-interventie-pentru-agricultura', 'institutul-national-de-statistica']);

    expect($datasets)->toHaveCount(2)
        ->and($datasets[0]->id)->toBe('ds-decoy')     // newest by modified
        ->and($datasets[1]->id)->toBe('ds-siruta');
});

it('returns null when no dataset carries the named file in a preferred format', function (): void {
    // siruta exists only as XML here; a CSV-only preference finds nothing.
    expect(ckan(ckanCatalogue())->locate('SIRUTA', 'siruta', ['ods'], ['institutul-national-de-statistica']))->toBeNull();
});

it('reads a file\'s format from its extension, not the catalogue\'s hand-typed label', function (): void {
    $catalogue = json_encode(['result' => ['results' => [[
        'id' => 'ds-ap', 'title' => 'Achiziții publice 2026', 'metadata_modified' => '2026-10-01T00:00:00',
        'organization' => ['name' => 'agentia-pentru-agenda-digitala-a-romaniei'],
        'resources' => [
            // ADR's real labels: a dot, a wrong extension, a workbook labelled as another.
            ['id' => 'a', 'format' => '.xlsx', 'url' => 'https://data.gov.ro/d/ap/resource/a/download/raport-contracte-ti-2026.xlsx'],
            ['id' => 'b', 'format' => 'xls', 'url' => 'https://data.gov.ro/d/ap/resource/b/download/raport-contracte-tiii.xlsx'],
            ['id' => 'c', 'format' => '.xlsx', 'url' => 'https://data.gov.ro/d/ap/resource/c/download/datagov-raport-contracte_tii.ods'],
            // No extension to go by: the label, its dot dropped.
            ['id' => 'd', 'format' => '.CSV', 'url' => 'https://data.gov.ro/d/ap/resource/d/download/export', 'name' => 'export'],
        ],
    ]]]], JSON_THROW_ON_ERROR);

    $formats = array_map(static fn ($r): string => $r->format, ckan($catalogue)->datasets('Achiziții', ['agentia-pentru-agenda-digitala-a-romaniei'])[0]->resources);

    expect($formats)->toBe(['xlsx', 'xlsx', 'ods', 'csv']);
});

it('asks the catalogue for the publishers\' own datasets and reads every page of them', function (): void {
    $fetcher = new class () implements HttpFetcher {
        /** @var list<string> */
        public array $asked = [];

        public function get(string $url, array $headers = []): FetchResponse
        {
            $this->asked[] = $url;
            parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
            $start = (int) $query['start'];
            // Three of the publisher's datasets, two to a page: the oldest only on the second.
            $all = array_map(static fn (int $year): array => [
                'id' => "ds-{$year}", 'title' => "Achiziții publice {$year}", 'metadata_modified' => "{$year}-06-01T00:00:00",
                'organization' => ['name' => 'agentia-pentru-agenda-digitala-a-romaniei'],
                'resources' => [['id' => "r{$year}", 'format' => 'XLSX', 'url' => "https://data.gov.ro/d/ds/resource/r{$year}/download/contracte-{$year}.xlsx", 'last_modified' => "{$year}-06-01T00:00:00", 'size' => 10]],
            ], [2025, 2024, 2023]);

            return new FetchResponse(200, json_encode(['result' => ['count' => 3, 'results' => array_slice($all, $start, 2)]], JSON_THROW_ON_ERROR));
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

    $client = new CkanClient($fetcher, new DataGovConfig('https://data.gov.ro', 2, 1000, 10));
    $titles = array_map(
        static fn ($dataset): string => $dataset->title,
        $client->datasets('Achiziții publice', ['agentia-pentru-agenda-digitala-a-romaniei', 'not a name) OR (x']),
    );

    parse_str((string) parse_url($fetcher->asked[0], PHP_URL_QUERY), $first);

    expect($titles)->toBe(['Achiziții publice 2025', 'Achiziții publice 2024', 'Achiziții publice 2023'])
        ->and($fetcher->asked)->toHaveCount(2)
        // Only a name as the catalogue spells one reaches its query syntax.
        ->and($first['fq'])->toBe('organization:(agentia-pentru-agenda-digitala-a-romaniei)');
});

it('asks nothing when no publisher is named', function (): void {
    expect(ckan(ckanCatalogue())->datasets('SIRUTA', []))->toBe([]);
});
