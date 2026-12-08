<?php

declare(strict_types=1);

namespace Kern\Operations\Services;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Kern\Operations\Tasks\OperationTask;
use RuntimeException;

/**
 * One in-flight run per task, across every process.
 *
 * Two imports of the same BNR day are not merely wasteful: they race on the same
 * `ext_source_document_versions` rows and can record two versions of identical bytes, which is a
 * provenance defect (`BLUEPRINT.md` §7.1), not a performance one. The lock is therefore taken in
 * the HTTP request — so a double-click is *refused* with an answer, rather than silently queued
 * twice — and released by the worker when the run ends.
 *
 * The TTL is a safety net, not the mechanism: a worker killed mid-run never reaches its release,
 * and without an expiry that task would be unrunnable until someone flushed the cache by hand.
 */
final readonly class OperationRunLock
{
    public function __construct(
        private CacheFactory $cache,
        private ConfigRepository $config,
    ) {
    }

    /** The owner token if the lock was taken, or `null` if a run is already in flight. */
    public function acquire(OperationTask $task): ?string
    {
        $lock = $this->store()->lock($this->name($task), $this->ttl());

        return $lock->get() ? $lock->owner() : null;
    }

    public function release(OperationTask $task, string $owner): void
    {
        $this->store()->restoreLock($this->name($task), $owner)->release();
    }

    /**
     * Release a lock whose owner token is gone.
     *
     * For a job the worker killed rather than threw into: it never reached the `finally` that
     * releases, and the token it held died with the process. Without this the lock stands for its
     * full time to live, and every scheduled run in that window returns having done nothing — which
     * is the half hour somebody spends wondering why the task looks idle.
     *
     * Deliberately not reachable from a request. Forcing a lock is how two imports end up racing on
     * the same rows, so it belongs to the one caller that can prove the holder is dead.
     */
    public function forceRelease(OperationTask $task): void
    {
        $this->store()->lock($this->name($task))->forceRelease();
    }

    /**
     * The atomic-lock capability, taken from the cache *store* rather than the repository: the
     * `Cache` contract has no `lock()`, only stores that implement `LockProvider` do.
     *
     * A store without it is refused loudly rather than degraded to "no locking". Both drivers this
     * application configures — Redis in every real environment, array under test — implement it, so
     * reaching this exception means the cache driver was changed to one that cannot make the
     * guarantee this class exists to provide, and silently dropping it would let two imports race
     * on the same `ext_source_document_versions` rows with nothing reporting why.
     */
    private function store(): LockProvider
    {
        $store = $this->cache->store()->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException('The configured cache store provides no atomic locks.');
        }

        return $store;
    }

    private function name(OperationTask $task): string
    {
        // By command, not by key: two tasks running one command (an import and its backfill) write the same
        // rows, so they must not run at once either.
        return 'operations:run:' . $task->command;
    }

    private function ttl(): int
    {
        $seconds = $this->config->get('operations.runs.lock_seconds');

        return is_int($seconds) && $seconds > 0 ? $seconds : 1800;
    }
}
