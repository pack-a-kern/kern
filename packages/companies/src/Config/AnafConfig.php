<?php

declare(strict_types=1);

namespace Kern\Companies\Config;

/**
 * How the package reads ANAF's VAT web service: the endpoint, how many CUIs one request may carry (the
 * service allows up to 100), and how long a stored tax-status snapshot is served before it is refetched.
 * Values from the environment, validated once by {@see CompaniesConfig}.
 */
final readonly class AnafConfig
{
    public function __construct(
        public string $tvaUrl,
        public int $batchSize,
        public int $statusTtlDays,
    ) {
    }
}
