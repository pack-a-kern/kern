<?php

declare(strict_types=1);

namespace Kern\Companies\Config;

/**
 * The discovery recipe for one bulk open-data source: the CKAN search that finds its dataset, the formats
 * it may be read from in order of preference (so a CSV is taken over an XLSX when both are published, and
 * an unstreamable format is simply never chosen), and the delimiter its CSV uses. Nothing here names a URL
 * or a resource id — those change each time the publisher re-issues the file; the search resolves the
 * current one at run time. Values from the environment, validated once by {@see CompaniesConfig}.
 *
 * `nomenclatureQuery` is for a source whose decoder files live in a *companion* dataset rather than beside
 * the data: ONRC publishes the `OD_*` data in the "Firme înregistrate…" dataset and the `N_*` decoders in a
 * separate "Nomenclatoare…" dataset, each re-issued per snapshot, so the decoders are discovered by their
 * own search. It is null for a source whose files are all in one dataset.
 *
 * `writeChunk` is for a source whose rows are wide (SEAP's carry long titles and a dozen references): rows per
 * write batch, smaller than the shared `COMPANIES_DATAGOV_WRITE_CHUNK` so a batch stays within a worker's
 * memory. Null for a source the shared batch suits.
 */
final readonly class BulkSourceConfig
{
    /**
     * @param  list<string>  $formatPreference
     * @param  non-empty-string  $delimiter
     * @param  list<string>  $publishers  the catalogue organizations (CKAN `organization.name`) whose datasets
     *     this source accepts; another publisher's dataset is never read, whatever its title or files
     * @param  positive-int|null  $writeChunk
     */
    public function __construct(
        public string $datasetQuery,
        public array $formatPreference,
        public string $delimiter,
        public array $publishers,
        public ?string $nomenclatureQuery = null,
        public ?int $writeChunk = null,
    ) {
    }
}
