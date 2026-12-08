<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Schema;
use Kern\Operations\DataTransferObjects\ScheduledTaskDefinition;
use Kern\Operations\Enums\TaskRunStatus;
use Kern\Operations\Enums\TaskRunTrigger;
use Kern\Operations\Jobs\RunOperationTask;
use Kern\Operations\Models\TaskRun;
use Kern\Operations\Services\OperationRunLock;
use Kern\Operations\Services\ScheduledTaskRegistry;
use Kern\Operations\Services\TaskModules;
use Kern\Operations\Services\TaskRunRecorder;
use Kern\Operations\Tasks\TaskRegistry;

it('registers a scheduled task only while it is enabled', function (): void {
    $registry = app(ScheduledTaskRegistry::class);

    expect(array_map(
        static fn (ScheduledTaskDefinition $definition): string => $definition->task->key,
        $registry->schedulable(),
    ))->toContain('fx.import_daily');

    $registry->setEnabled(declaredTask('fx.import_daily'), false, null);

    // The task disabled here, not the whole list: other tasks are scheduled too.
    expect(array_map(
        static fn (ScheduledTaskDefinition $definition): string => $definition->task->key,
        $registry->schedulable(),
    ))->not->toContain('fx.import_daily');
});

it('never registers a task the code does not declare schedulable', function (): void {
    $registry = app(ScheduledTaskRegistry::class);

    // Even with a stored flag saying otherwise: `enabled` is a pause switch, not a way to put a
    // manual-only command on a timer.
    $registry->setEnabled(declaredTask('legislation.reindex'), true, null);

    expect(array_map(
        static fn (ScheduledTaskDefinition $definition): string => $definition->task->key,
        $registry->schedulable(),
    ))->not->toContain('legislation.reindex');
});

it('drops a scheduled task whose cron expression is not configured', function (): void {
    // Timing lives in config, so an operator who blanks it removes the entry rather than getting a
    // task registered with an invalid expression, which `CronExpression` would reject at tick time.
    foreach (app(TaskRegistry::class)->all() as $task) {
        if ($task->schedule !== null) {
            config()->set($task->schedule, '');
        }
    }

    expect(app(ScheduledTaskRegistry::class)->schedulable())->toBe([]);
});

it('falls back to the code defaults rather than taking the scheduler down with the database', function (): void {
    // The scheduler re-evaluates the whole schedule every minute. If reading the pause flags threw,
    // `schedule:run` would abort and nothing would run that minute — including the heartbeat that
    // reports the scheduler healthy. Dropping the table simulates the unreachable-database case.
    Schema::drop('scheduled_tasks');

    $definitions = app(ScheduledTaskRegistry::class)->schedulable();

    expect(array_map(
        static fn (ScheduledTaskDefinition $definition): string => $definition->task->key,
        $definitions,
    ))->toContain('fx.import_daily');
});

it('records a run with the command exit code, not merely that nothing threw', function (): void {
    // `kern:access:sync` is the one declared task that is safe to execute here: it reaches no
    // network and writes only to the permission tables this suite already rebuilds.
    $task = declaredTask('access.sync');

    (new RunOperationTask($task, TaskRunTrigger::MANUAL, null))
        ->handle(app(Kernel::class), app(TaskRunRecorder::class), app(OperationRunLock::class), app(TaskModules::class));

    $run = TaskRun::query()->where('task_key', $task->key)->first();

    expect($run)->not->toBeNull()
        ->and($run?->status)->toBe(TaskRunStatus::SUCCEEDED)
        ->and($run?->exit_code)->toBe(0)
        ->and($run?->finished_at)->not->toBeNull();
});

it('skips a run while another run of the same task holds the lock', function (): void {
    $task = declaredTask('access.sync');
    $lock = app(OperationRunLock::class);

    expect($lock->acquire($task))->not->toBeNull();

    (new RunOperationTask($task, TaskRunTrigger::SCHEDULED, null))
        ->handle(app(Kernel::class), app(TaskRunRecorder::class), $lock, app(TaskModules::class));

    // No ledger row at all: the run never started, so recording one would claim work that did not
    // happen.
    expect(TaskRun::query()->count())->toBe(0);
});
