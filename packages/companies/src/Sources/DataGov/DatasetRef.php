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

    /** The year a yearly dataset is for, as its title names it ("Achiziții publice 2026"), or null. */
    public function year(): ?int
    {
        return self::yearOf($this->title);
    }

    /** The first year (2000–2099) written in `$text`, or null. */
    public static function yearOf(string $text): ?int
    {
        return preg_match('/(20\d{2})/', $text, $matches) === 1 ? (int) $matches[1] : null;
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

        return $this->preferred(
            static fn (ResourceRef $resource): bool => $needle === '' || str_contains(mb_strtolower($resource->fileName), $needle),
            $formatPreference,
        );
    }

    /**
     * The resource for `$year` whose file name contains `$nameNeedle`, underscores aside, in the most-preferred
     * available format. For a publisher whose names drift and whose datasets are not always what their title
     * says: the Ministry's `web_uu_an2024.txt` was `webuuan2018.txt`, and its "2020" dataset is an archive of
     * 2011–2020 — so a file is taken by the year its own name carries, never by the dataset's title. Of two that
     * match in one format, the more recently updated: 2015's `webiran2015.txt` (2019) re-issues `webir2015.txt` (2018).
     *
     * @param  list<string>  $formatPreference  lower-case formats, best first
     */
    public function resourceFor(string $nameNeedle, int $year, array $formatPreference): ?ResourceRef
    {
        $needle = self::bare($nameNeedle);

        return $this->preferred(
            static fn (ResourceRef $resource): bool => str_contains(self::bare($resource->fileName), $needle)
                && self::yearOf($resource->fileName) === $year,
            $formatPreference,
            newerWins: true,
        );
    }

    /**
     * @param  callable(ResourceRef): bool  $matches
     * @param  list<string>  $formatPreference
     * @param  bool  $newerWins  of two in one format, the more recently updated; else the first listed
     */
    private function preferred(callable $matches, array $formatPreference, bool $newerWins = false): ?ResourceRef
    {
        $bestRank = null;
        $best = null;

        foreach ($this->resources as $resource) {
            if (! $matches($resource)) {
                continue;
            }

            $rank = array_search($resource->format, $formatPreference, true);

            if ($rank === false) {
                continue;
            }

            if ($best === null || $rank < $bestRank
                || ($newerWins && $rank === $bestRank && (string) $resource->lastModified > (string) $best->lastModified)) {
                $bestRank = $rank;
                $best = $resource;
            }
        }

        return $best;
    }

    /** A file name lower-cased with its underscores dropped: `web_uu_an2024` and `webuuan2018` read alike. */
    private static function bare(string $name): string
    {
        return str_replace('_', '', mb_strtolower(trim($name)));
    }
}
