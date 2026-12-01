<?php

declare(strict_types=1);

namespace Kern\Companies\Config;

/**
 * Where raw source answers are kept as evidence: the disk the framework resolves and the prefix every key
 * sits under. Values from the environment, validated once by {@see CompaniesConfig}.
 */
final readonly class StorageConfig
{
    public function __construct(
        public string $disk,
        public string $prefix,
    ) {
    }
}
