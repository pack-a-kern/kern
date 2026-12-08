<?php

declare(strict_types=1);

namespace Kern\Operations\Services;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Support\Facades\Cache;
use Kern\Operations\DataTransferObjects\OperationsActivity;
use Kern\Operations\Models\TaskRun;
use Kern\Operations\Repositories\TaskRunRepository;
use Kern\Operations\Tasks\TaskRegistry;
use Laravel\Horizon\Contracts\WorkloadRepository;
use Throwable;

/**
 * Assembles {@see OperationsActivity} for the topbar — the queues and the running tasks, from the
 * sources the operations screen already trusts, never a hand-kept list of queue names.
 *
 * The per-queue counts come from Horizon's workload (its own grouping, so every configured queue is
 * there and a new one needs no change here). Whether the queue is moving comes from
 * {@see ProbeQueueStatus}'s master status. The failure total is the walked count the Jobs tab reads
 * ({@see ReadQueueJobs::retrievableTotal()}), not the Redis index counter, which over-reports stale
 * ids. The running tasks are the ledger's open runs ({@see TaskRunRepository::running()}).
 *
 * Every read is guarded: Horizon being unreachable is the incident during which this is asked, so an
 * unavailable probe reports `available: false` rather than throwing or claiming an idle queue.
 */
final readonly class ProbeOperationsActivity
{
    /**
     * How long the walked failure total is cached. This endpoint is polled by every operator's
     * browser, and the walk reads Horizon's whole failed-jobs index; a few seconds keeps repeated
     * polls — and several operators at once — from each re-walking it, while staying live enough that
     * a cleared backlog shows through almost at once.
     */
    private const FAILED_TOTAL_TTL_SECONDS = 5;

    public function __construct(
        private WorkloadRepository $workload,
        private ProbeQueueStatus $queueStatus,
        private ReadQueueJobs $jobs,
        private TaskRunRepository $runs,
        private TaskModules $modules,
        private TaskRegistry $tasks,
    ) {
    }

    /** @param  Authorizable|null  $viewer  whose topbar it is: a task they may not see is not named to them */
    public function __invoke(?Authorizable $viewer): OperationsActivity
    {
        $snapshot = ($this->queueStatus)();
        $available = $snapshot->available;

        $queues = [];
        $pending = 0;

        try {
            foreach ($this->workload->get() as $entry) {
                /** @var array<string, mixed> $row */
                $row = (array) $entry;
                $name = isset($row['name']) && is_string($row['name']) ? $row['name'] : '';

                if ($name === '') {
                    continue;
                }

                $waiting = isset($row['length']) && is_numeric($row['length']) ? (int) $row['length'] : 0;
                $processes = isset($row['processes']) && is_numeric($row['processes']) ? (int) $row['processes'] : 0;
                $queues[] = ['name' => $name, 'waiting' => $waiting, 'processes' => $processes];
                $pending += $waiting;
            }
        } catch (Throwable $exception) {
            report($exception);
            $available = false;
            $queues = [];
            $pending = 0;
        }

        $running = array_map(
            static fn (TaskRun $run): array => [
                'key' => $run->task_key,
                'since' => $run->started_at->toIso8601String(),
            ],
            array_values(array_filter(
                $this->runs->running(),
                // A run whose task this installation no longer declares is not shown: whose it was cannot be
                // told, and a run of a module the viewer may not see must stay out of their topbar.
                fn (TaskRun $run): bool => ($task = $this->tasks->find($run->task_key)) !== null
                    && $this->modules->canSee($task, $viewer),
            )),
        );

        return new OperationsActivity(
            available: $available,
            moving: $available && $snapshot->masterStatus === 'running',
            pending: $pending,
            // Jobs a worker has in hand right now. A plain queued job — a year being read — leaves the
            // backlog the moment it is picked up and records no run in the task ledger, so without this
            // the topbar went idle for the minutes it ran. Reserved jobs fill that gap.
            active: $this->jobs->activeTotal(),
            failed: $this->failedTotal(),
            queues: $queues,
            running: $running,
        );
    }

    private function failedTotal(): int
    {
        try {
            // Read back as an int, not trusted to keep its type: the Redis store keeps a number raw and
            // returns it as a numeric string, so every poll inside the TTL failed the return type and
            // the topbar reported no failures while there were some.
            return (int) Cache::remember(
                'operations.activity.failed-total',
                self::FAILED_TOTAL_TTL_SECONDS,
                fn (): int => $this->jobs->retrievableTotal('failed'),
            );
        } catch (Throwable $exception) {
            report($exception);

            return 0;
        }
    }
}
