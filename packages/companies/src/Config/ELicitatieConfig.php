<?php

declare(strict_types=1);

namespace Kern\Companies\Config;

/**
 * How the package reads SEAP/e-licitatie's public JSON API: the live host and the historic one (the
 * archive before 2019 answers on a parallel host), how many records a page asks for, and how many rows a
 * write batches. Values from the environment, validated once by {@see CompaniesConfig}.
 */
final readonly class ELicitatieConfig
{
    public function __construct(
        public string $baseUrl,
        public string $historicBaseUrl,
        public int $pageSize,
        public int $writeChunk,
    ) {
    }
}
