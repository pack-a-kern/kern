<?php

declare(strict_types=1);

namespace Kern\Companies\Config;

/**
 * How the package reads the courts' portal web service: the endpoint and the most cases to keep from one
 * answer (the service returns up to a thousand). Values from the environment, validated once by
 * {@see CompaniesConfig}.
 */
final readonly class PortalConfig
{
    public function __construct(
        public string $queryUrl,
        public int $maxCases,
    ) {
    }
}
