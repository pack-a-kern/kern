<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Anaf;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Kern\Companies\Config\AnafConfig;
use Kern\Companies\Config\HttpConfig;
use RuntimeException;

/**
 * Keeps requests to ANAF at least `requestIntervalSeconds` apart — across every process at once, not within
 * one: the background refresh and a one-company refresh run in different processes, and the service's limit
 * (one request a second) is the installation's to keep, whoever is asking.
 *
 * The turn is an atomic cache lock taken for the interval and never released: it expires on its own the
 * interval after it was taken, which is the gap. A caller whose turn has not come waits, no longer than a
 * request itself may take; past that, the wait fails like a request that timed out.
 */
final readonly class AnafPace
{
    private const LOCK = 'companies:anaf:request-turn';

    public function __construct(
        private CacheFactory $cache,
        private AnafConfig $anaf,
        private HttpConfig $http,
    ) {
    }

    public function await(): void
    {
        $store = $this->cache->store()->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException('The cache store provides no atomic locks, so requests to ANAF cannot be paced.');
        }

        $store->lock(self::LOCK, $this->anaf->requestIntervalSeconds)->block($this->http->timeoutSeconds);
    }
}
