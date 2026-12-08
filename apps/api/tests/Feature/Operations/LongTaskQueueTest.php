<?php

declare(strict_types=1);

namespace Tests\Feature\Operations\LongTaskQueueTest;

use Kern\Operations\Enums\TaskRunTrigger;
use Kern\Operations\Jobs\RunOperationTask;
use Kern\Operations\Tasks\TaskRegistry;

/**
 * The tasks that read a source's history run where they may take minutes; the rest stay on the
 * sixty-second queue. The bank backfill and a year of exchange rates were both stopped there.
 */
it('sends a task that reads history to the long-task queue, with its time', function (): void {
    $job = new RunOperationTask(declaredTask('banks.backfill'), TaskRunTrigger::MANUAL, null);

    expect($job->queue)->toBe(config('operations.long_tasks.queue'))
        ->and($job->timeout)->toBe(config('operations.long_tasks.timeout_seconds'));
});

it('leaves every other task on the default queue', function (): void {
    foreach (app(TaskRegistry::class)->all() as $task) {
        if (! $task->long) {
            $job = new RunOperationTask($task, TaskRunTrigger::MANUAL, null);

            expect([$job->queue, $job->timeout])->toBe([null, null], $task->key);
        }
    }
});

it('has a worker for that queue that outlasts the job, and a retry window that outlasts the worker', function (): void {
    $supervisor = 'horizon.defaults.supervisor-operations-long';
    $timeout = config()->integer($supervisor . '.timeout');

    expect(config()->array($supervisor . '.queue'))->toBe([config()->string('operations.long_tasks.queue')])
        ->and($timeout)->toBeGreaterThanOrEqual(config()->integer('operations.long_tasks.timeout_seconds'))
        ->and(config()->integer('queue.connections.' . config()->string($supervisor . '.connection') . '.retry_after'))->toBeGreaterThan($timeout);
});
