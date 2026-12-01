<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\DataGov;

/**
 * One dataset in data.gov.ro's catalogue with all its files. A dataset is often a set of related files — the
 * ONRC company dump is a dataset of seven: the firms, their states, their authorised activities and the
 * nomenclatures that decode them — so a source reaches the one it wants by name through {@see resource()},
 * rather than assuming a dataset holds a single file.
 */
final readonly class DatasetRef
{
    /**
     * @param  list<ResourceRef>  $resources
     */
    public function __construct(
        public string $id,
        public string $title,
        public ?string $lastModified,
        public array $resources,
    ) {
    }

    /**
     * The resource whose file name contains `$nameNeedle` (case-insensitive) in the most-preferred available
     * format; the needle empty matches any file, so a single-file dataset is reached without naming it.
     *
     * @param  list<string>  $formatPreference  lower-case formats, best first
     */
    public function resource(string $nameNeedle, array $formatPreference): ?ResourceRef
    {
        $needle = mb_strtolower(trim($nameNeedle));
        $bestRank = null;
        $best = null;

        foreach ($this->resources as $resource) {
            if ($needle !== '' && ! str_contains(mb_strtolower($resource->fileName), $needle)) {
                continue;
            }

            $rank = array_search($resource->format, $formatPreference, true);

            if ($rank === false) {
                continue;
            }

            if ($best === null || $rank < $bestRank) {
                $bestRank = $rank;
                $best = $resource;
            }
        }

        return $best;
    }
}
