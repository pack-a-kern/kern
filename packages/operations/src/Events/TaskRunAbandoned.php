<?php

declare(strict_types=1);

namespace Kern\Operations\Events;

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A task's run was ended from outside — its worker stopped at the time limit, or the run's job found abandoned
 * after a restart — and recorded as failed by {@see \Kern\Operations\Jobs\RunOperationTask::failed()}. Nothing in the
 * command ran its own clean-up then, so a module that keeps records of its own (an import's steps) closes them on
 * this: whatever it opened since `$startedAt` and still shows as running was the abandoned run's.
 */
final readonly class TaskRunAbandoned
{
    use Dispatchable;

    public function __construct(
        public string $taskKey,
        public ?string $module,
        public CarbonImmutable $startedAt,
        public string $reason,
    ) {
    }
}
