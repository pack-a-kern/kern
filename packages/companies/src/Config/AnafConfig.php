<?php

declare(strict_types=1);

namespace Kern\Companies\Config;

/**
 * How the package reads ANAF's VAT web service: the endpoint, how many CUIs one request may carry (the
 * service allows up to 100), how long a stored tax-status snapshot counts as current, how many companies one
 * background run checks, and the least time between two requests — across every process, since the
 * service allows one a second.
 * Values from the environment, validated once by {@see CompaniesConfig}.
 */
final readonly class AnafConfig
{
    /** @param positive-int $batchSize */
    public function __construct(
        public string $tvaUrl,
        public int $batchSize,
        public int $statusTtlDays,
        public int $refreshPerRun,
        public int $requestIntervalSeconds,
        /** Whether opening a company whose snapshot is due checks it with ANAF then. */
        public bool $live,
        /** How long that check waits for its turn before the page is answered with what is held. */
        public int $liveWaitSeconds,
    ) {
    }
}
