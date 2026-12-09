<?php

declare(strict_types=1);

namespace Kern\Companies\Config;

/**
 * How the package reads the courts' portal web service: the endpoint, the most cases to keep from one
 * answer (the service returns up to a thousand), and how many hours a company's cases stand before someone
 * opening its page may ask the portal again, and how many lookups visitors may set off a minute across the whole
 * installation (the portal is a public service; no one visitor, nor all of them, may lean on it). Values from the environment, validated once by
 * {@see CompaniesConfig}.
 */
final readonly class PortalConfig
{
    public function __construct(
        public string $queryUrl,
        public int $maxCases,
        public int $refreshHours,
        public int $lookupsPerMinute,
    ) {
    }
}
