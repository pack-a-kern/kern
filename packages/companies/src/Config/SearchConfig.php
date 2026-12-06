<?php

declare(strict_types=1);

namespace Kern\Companies\Config;

/**
 * The read side's one bound: the most companies a name search returns, and the most recent contracts a
 * profile shows. From the environment, validated once by {@see CompaniesConfig}.
 */
final readonly class SearchConfig
{
    public function __construct(
        public int $maxResults,
        public int $profileContracts,
        public int $minTermLength,
    ) {
    }
}
