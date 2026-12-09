<?php

declare(strict_types=1);

namespace Kern\Companies\Config;

/**
 * What the ingestion status shows: how many of each source's latest runs it lists beside the newest, and how
 * many of a source's kept files one page of its file list holds. Values from the environment, validated once
 * by {@see CompaniesConfig}.
 */
final readonly class StatusConfig
{
    public function __construct(
        public int $recentRuns,
        public int $filesPerPage,
    ) {
    }
}
