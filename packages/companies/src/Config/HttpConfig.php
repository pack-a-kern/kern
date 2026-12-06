<?php

declare(strict_types=1);

namespace Kern\Companies\Config;

/**
 * How the package reaches a source: the hosts it may reach at all, the agent it presents and how long it
 * waits — for an answer, and, separately, for a whole published file to arrive, which takes minutes. Values from the environment, validated once by {@see CompaniesConfig}.
 */
final readonly class HttpConfig
{
    /**
     * @param  list<string>  $allowedHosts
     */
    public function __construct(
        public string $userAgent,
        public int $timeoutSeconds,
        public int $downloadTimeoutSeconds,
        public int $maxRedirects,
        public int $maxDownloadBytes,
        public array $allowedHosts,
    ) {
    }
}
