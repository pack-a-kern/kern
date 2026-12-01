<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\DataGov;

use Illuminate\Support\Arr;
use JsonException;
use Kern\Companies\Config\DataGovConfig;
use Kern\Companies\Contracts\HttpFetcher;
use RuntimeException;

/**
 * Find the current file for a bulk source in data.gov.ro's CKAN catalogue (ADR 0032). A publisher re-issues
 * its dataset on every update — a new resource id, a new URL, the year in the title — so nothing is pinned:
 * the search runs at import time and resolves whatever is current. Among the datasets a query returns, the
 * best resource is the one in the most-preferred available format, newest first; a format the package
 * cannot stream is never considered, because the preference list only ever names streamable formats.
 */
final readonly class CkanClient
{
    public function __construct(
        private HttpFetcher $fetcher,
        private DataGovConfig $config,
    ) {
    }

    /**
     * @param  list<string>  $formatPreference  lower-case formats, best first
     */
    public function findResource(string $query, array $formatPreference): ?ResourceRef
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
            return null;
        }

        $bestRank = null;
        $bestTs = null;
        $best = null;

        foreach ($datasets as $dataset) {
            if (! is_array($dataset) || ! is_array($dataset['resources'] ?? null)) {
                continue;
            }

            foreach ($dataset['resources'] as $resource) {
                if (! is_array($resource)) {
                    continue;
                }

                $format = strtolower(trim((string) ($resource['format'] ?? '')));
                $rank = array_search($format, $formatPreference, true);
                $href = trim((string) ($resource['url'] ?? ''));

                if ($rank === false || $href === '') {
                    continue;
                }

                $modified = self::modified($resource, $dataset);
                $ts = is_string($modified) ? (strtotime($modified) ?: 0) : 0;

                if ($best !== null && ! self::better($rank, $ts, $bestRank, $bestTs)) {
                    continue;
                }

                $bestRank = $rank;
                $bestTs = $ts;
                $best = new ResourceRef(
                    datasetId: (string) ($dataset['id'] ?? ''),
                    datasetTitle: (string) ($dataset['title'] ?? ''),
                    resourceId: (string) ($resource['id'] ?? ''),
                    url: $href,
                    format: $format,
                    lastModified: $modified,
                    sizeBytes: self::intOrNull($resource['size'] ?? null),
                    fileName: self::fileName($resource, $href),
                );
            }
        }

        return $best;
    }

    private static function better(int $rank, int $ts, int $bestRank, int $bestTs): bool
    {
        // A more-preferred format always wins; within one format, the newer file wins.
        return $rank !== $bestRank ? $rank < $bestRank : $ts > $bestTs;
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
