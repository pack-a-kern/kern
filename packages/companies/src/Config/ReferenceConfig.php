<?php

declare(strict_types=1);

namespace Kern\Companies\Config;

/**
 * The reference loaders' one bound: how many rows go in a single upsert when a nomenclature (SIRUTA, CAEN)
 * is loaded from a file. From the environment, validated once by {@see CompaniesConfig}.
 */
final readonly class ReferenceConfig
{
    public function __construct(public int $loadChunk)
    {
    }
}
