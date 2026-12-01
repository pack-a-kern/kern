<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\DataGov;

use Illuminate\Support\Arr;
use JsonException;
use Kern\Companies\Config\DataGovConfig;
use Kern\Companies\Contracts\HttpFetcher;
use RuntimeException;

/**
 * Find a bulk source's current files in data.gov.ro's CKAN catalogue (ADR 0032). A publisher re-issues its
 * dataset on every update — a new resource id, a new URL, the year in the title — so nothing is pinned: the
 * search runs at import time and resolves whatever is current.
 *
 * A full-text query is loose — an unrelated newer dataset can out-rank the one wanted — so discovery is by
 * the file, not by rank: {@see locate()} walks the matches, newest first, and returns the first dataset that
 * actually carries the named file. {@see datasets()} returns them all for a source (the Ministry of Finance)
 * that must choose by something other than recency, such as the latest financial year.
 */
final readonly class CkanClient
{
    public function __construct(
        private HttpFetcher $fetcher,
        private DataGovConfig $config,
    ) {
    }

    /**
     * Every dataset matching the query, newest-first, each with its files.
     *
     * @return list<DatasetRef>
     */
    public function datasets(string $query): array
    {
        $url = rtrim($this->config->ckanBaseUrl, '/') . '/api/3/action/package_search?' . http_build_query([
            'q' => $query,
            'rows' => $this->config->searchRows,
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

        $datasets = Arr::get($data, 'result.results');

        if (! is_array($datasets)) {
            return [];
        }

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

            $resources = [];
            foreach ($dataset['resources'] as $resource) {
                if (is_array($resource)) {
                    $resources[] = self::resourceRef($resource, $dataset);
                }
            }

            if ($resources !== []) {
                $out[] = new DatasetRef(
                    id: (string) ($dataset['id'] ?? ''),
                    title: (string) ($dataset['title'] ?? ''),
                    lastModified: is_string($dataset['metadata_modified'] ?? null) ? $dataset['metadata_modified'] : null,
                    resources: $resources,
                );
            }
        }

        return $out;
    }

    /**
     * The newest dataset that carries a file whose name contains `$needle` in a preferred format, with that
     * file. Returns the dataset too, so a source that reads several sibling files reaches them from it.
     *
     * @param  list<string>  $formatPreference  lower-case formats, best first
     * @return array{0: DatasetRef, 1: ResourceRef}|null
     */
    public function locate(string $query, string $needle, array $formatPreference): ?array
    {
        foreach ($this->datasets($query) as $dataset) {
            $resource = $dataset->resource($needle, $formatPreference);

            if ($resource !== null) {
                return [$dataset, $resource];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $resource
     * @param  array<string, mixed>  $dataset
     */
    private static function resourceRef(array $resource, array $dataset): ResourceRef
    {
        $href = trim((string) ($resource['url'] ?? ''));

        return new ResourceRef(
            datasetId: (string) ($dataset['id'] ?? ''),
            datasetTitle: (string) ($dataset['title'] ?? ''),
            resourceId: (string) ($resource['id'] ?? ''),
            url: $href,
            format: strtolower(trim((string) ($resource['format'] ?? ''))),
            lastModified: self::modified($resource, $dataset),
            sizeBytes: self::intOrNull($resource['size'] ?? null),
            fileName: self::fileName($resource, $href),
        );
    }

    /**
     * @param  array<string, mixed>  $resource
     * @param  array<string, mixed>  $dataset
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
     * @param  array<string, mixed>  $resource
     */
    private static function fileName(array $resource, string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $base = $path !== '' ? basename($path) : '';

        if ($base !== '' && str_contains($base, '.')) {
            return $base;
        }

        $name = trim((string) ($resource['name'] ?? ''));

        return $name !== '' ? $name : ($base !== '' ? $base : 'resource');
    }

    private static function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
