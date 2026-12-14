<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\DataGov;

use Illuminate\Support\Arr;
use JsonException;
use Kern\Companies\Config\DataGovConfig;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Support\Value;
use RuntimeException;

/**
 * Find a bulk source's current files in data.gov.ro's CKAN catalogue (ADR 0032). A publisher re-issues its
 * dataset on every update — a new resource id, a new URL, the year in the title — so nothing is pinned: the
 * search runs at import time and resolves whatever is current.
 *
 * A full-text query is loose — another institution's newer dataset can out-rank the one wanted (APIA's farm
 * parcels for "SIRUTA", a ministry's own procurement list for "Achiziții publice") — so only the datasets of
 * the source's own publishers are considered, by the catalogue organization's `name` (stable, where its
 * title is renamed), and discovery is by the file, not by rank: {@see locate()} walks those, newest first, and
 * returns the first that actually carries the named file. {@see datasets()} returns them all for a source (the Ministry of Finance)
 * that must choose by something other than recency, such as the latest financial year.
 */
final readonly class CkanClient
{
    /** Extensions that name a data format outright, trusted over the catalogue's label. */
    private const DATA_EXTENSIONS = ['csv', 'txt', 'tsv', 'xlsx', 'xls', 'ods', 'json', 'xml', 'zip'];

    public function __construct(
        private HttpFetcher $fetcher,
        private DataGovConfig $config,
    ) {
    }

    /** The most datasets one search reads, however many pages: a guard against a catalogue that never ends. */
    private const MAX_RESULTS = 1000;

    /**
     * Every dataset matching the query that one of `$publishers` published, newest-first, each with its files.
     *
     * The catalogue is asked for those publishers' datasets alone, and read to its last page. A free-text search
     * matches every publisher's — "Achiziții publice" is a hundred and sixty datasets, most of them a hospital's
     * or a county's yearly plan — and only its first page was read, so a publisher's older datasets fell past it:
     * ADR's procurement for 2023 and every year before 2022 was never found.
     *
     * @param  list<string>  $publishers  catalogue organization names, lower-case
     * @return list<DatasetRef>
     */
    public function datasets(string $query, array $publishers): array
    {
        // Names as the catalogue spells them, and nothing else: they go into its query syntax.
        $organizations = array_values(array_filter($publishers, static fn (string $name): bool => preg_match('/^[a-z0-9][a-z0-9_-]*$/', $name) === 1));

        if ($organizations === []) {
            return [];
        }

        $datasets = [];
        $start = 0;

        do {
            [$page, $count] = $this->search($query, $organizations, $start);
            array_push($datasets, ...$page);
            $start += $this->config->searchRows;
        } while ($page !== [] && $start < $count && $start < self::MAX_RESULTS);

        // Order newest-first ourselves rather than trust the catalogue's sort.
        usort($datasets, static function ($a, $b): int {
            $ta = is_array($a) && is_string($a['metadata_modified'] ?? null) ? (strtotime($a['metadata_modified']) ?: 0) : 0;
            $tb = is_array($b) && is_string($b['metadata_modified'] ?? null) ? (strtotime($b['metadata_modified']) ?: 0) : 0;

            return $tb <=> $ta;
        });

        $out = [];
        foreach ($datasets as $dataset) {
            if (! is_array($dataset) || ! is_array($dataset['resources'] ?? null)) {
                continue;
            }

            $publisher = Arr::get($dataset, 'organization.name');

            if (! is_string($publisher) || ! in_array(strtolower($publisher), $publishers, true)) {
                continue;
            }

            $resources = [];
            foreach ($dataset['resources'] as $resource) {
                if (is_array($resource)) {
                    $resources[] = self::resourceRef($resource, $dataset);
                }
            }

            if ($resources !== []) {
                $out[] = new DatasetRef(
                    id: Value::text($dataset['id'] ?? null),
                    title: Value::text($dataset['title'] ?? null),
                    lastModified: is_string($dataset['metadata_modified'] ?? null) ? $dataset['metadata_modified'] : null,
                    resources: $resources,
                );
            }
        }

        return $out;
    }

    /**
     * One page of the publishers' datasets matching the query, and how many there are in all.
     *
     * @param  non-empty-list<string>  $organizations
     * @return array{0: list<mixed>, 1: int}
     */
    private function search(string $query, array $organizations, int $start): array
    {
        $url = rtrim($this->config->ckanBaseUrl, '/') . '/api/3/action/package_search?' . http_build_query([
            'q' => $query,
            'fq' => 'organization:(' . implode(' OR ', $organizations) . ')',
            'rows' => $this->config->searchRows,
            'start' => $start,
            'sort' => 'metadata_modified desc',
        ]);

        $response = $this->fetcher->get($url, ['Accept' => 'application/json']);

        if (! $response->successful()) {
            throw new RuntimeException("data.gov.ro CKAN answered {$response->status} searching for '{$query}'.");
        }

        try {
            $data = $response->json();
        } catch (JsonException) {
            throw new RuntimeException("data.gov.ro CKAN gave an unreadable answer searching for '{$query}'.");
        }

        $page = Arr::get($data, 'result.results');
        $page = is_array($page) ? array_values($page) : [];
        $count = Arr::get($data, 'result.count');

        return [$page, is_int($count) ? $count : count($page)];
    }

    /**
     * The newest dataset that carries a file whose name contains `$needle` in a preferred format, with that
     * file. Returns the dataset too, so a source that reads several sibling files reaches them from it.
     *
     * @param  list<string>  $formatPreference  lower-case formats, best first
     * @param  list<string>  $publishers  catalogue organization names, lower-case
     * @return array{0: DatasetRef, 1: ResourceRef}|null
     */
    public function locate(string $query, string $needle, array $formatPreference, array $publishers): ?array
    {
        foreach ($this->datasets($query, $publishers) as $dataset) {
            $resource = $dataset->resource($needle, $formatPreference);

            if ($resource !== null) {
                return [$dataset, $resource];
            }
        }

        return null;
    }

    /**
     * @param  array<mixed>  $resource
     * @param  array<mixed>  $dataset
     */
    private static function resourceRef(array $resource, array $dataset): ResourceRef
    {
        $href = Value::text($resource['url'] ?? null);
        $fileName = self::fileName($resource, $href);

        return new ResourceRef(
            datasetId: Value::text($dataset['id'] ?? null),
            datasetTitle: Value::text($dataset['title'] ?? null),
            resourceId: Value::text($resource['id'] ?? null),
            url: $href,
            format: self::format($fileName, Value::text($resource['format'] ?? null)),
            lastModified: self::modified($resource, $dataset),
            sizeBytes: Value::intOrNull($resource['size'] ?? null),
            fileName: $fileName,
            title: Value::text($resource['name'] ?? null),
        );
    }

    /**
     * @param  array<mixed>  $resource
     * @param  array<mixed>  $dataset
     */
    private static function modified(array $resource, array $dataset): ?string
    {
        foreach ([$resource['last_modified'] ?? null, $resource['created'] ?? null, $dataset['metadata_modified'] ?? null] as $value) {
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * @param  array<mixed>  $resource
     */
    private static function fileName(array $resource, string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $base = $path !== '' ? basename($path) : '';

        if ($base !== '' && str_contains($base, '.')) {
            return $base;
        }

        // The resource's title is free text: only its last segment can name a file.
        $name = basename(str_replace('\\', '/', Value::text($resource['name'] ?? null)));

        return $name !== '' ? $name : ($base !== '' ? $base : 'resource');
    }

    /**
     * What the file is, by its own extension when that names a data format — the catalogue's label is typed by
     * hand and often wrong: `.xlsx` with a dot, `xls` on an `.xlsx` file, `.xlsx` on an `.ods` one. A file with
     * no such extension falls back to the label, its dot dropped.
     */
    private static function format(string $fileName, string $label): string
    {
        $extension = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        return in_array($extension, self::DATA_EXTENSIONS, true)
            ? $extension
            : ltrim(strtolower(trim($label)), '.');
    }

}
