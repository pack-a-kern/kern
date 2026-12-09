<?php

declare(strict_types=1);

namespace Kern\Companies\Http;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use RuntimeException;

/**
 * Keeps a source's requests a set interval apart — across every process at once, not within one: a background
 * round and a one-record read run in different processes, and a service's limit is the installation's to keep,
 * whoever is asking.
 *
 * The turn is an atomic cache lock taken for the interval and never released: it expires on its own the
 * interval after it was taken, which is the gap. A caller whose turn has not come waits up to the time it
 * allows; past that, the wait fails with {@see \Illuminate\Contracts\Cache\LockTimeoutException}.
 */
final readonly class RequestTurn
{
    public function __construct(
        private CacheFactory $cache,
    ) {
    }

    public function await(string $source, int $intervalSeconds, int $waitSeconds): void
    {
        $store = $this->cache->store()->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException("The cache store provides no atomic locks, so requests to {$source} cannot be paced.");
        }

        $store->lock("companies:{$source}:request-turn", $intervalSeconds)->block($waitSeconds);
    }
}
