<?php

declare(strict_types=1);

namespace Kern\Companies\Config;

/**
 * How the package reaches data.gov.ro's open-data catalogue (CKAN): the catalogue's base URL, how many
 * datasets a discovery search scans before choosing a resource, and the rows-per-upsert batch every bulk
 * import writes in. Values from the environment, validated once by {@see CompaniesConfig}.
 */
final readonly class DataGovConfig
{
    /** @param positive-int $writeChunk */
    public function __construct(
        public string $ckanBaseUrl,
        public int $searchRows,
        public int $writeChunk,
        public int $snapshotMaxRemovedPercent,
    ) {
    }
}
