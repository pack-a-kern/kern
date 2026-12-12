<?php

declare(strict_types=1);

namespace Tests\Feature\Operations\KilledTaskRunTest;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Queue\TimeoutExceededException;
use Kern\Operations\Enums\TaskRunStatus;
use Kern\Operations\Enums\TaskRunTrigger;
use Kern\Operations\Events\TaskRunAbandoned;
use Kern\Operations\Jobs\RunOperationTask;
use Kern\Operations\Models\TaskRun;
use Kern\Operations\Services\OperationRunLock;
use Kern\Operations\Services\TaskModules;
use Kern\Operations\Services\TaskRunRecorder;
use Mockery;

/**
 * A task whose job the worker killed leaves a failure, not a run that never ends.
 *
 * A queue timeout does not raise into `handle()` — it fails the job and ends the process — so the
 * `catch` never runs and neither does the `finally`. Before this, the ledger row stayed `RUNNING`
 * for ever and the lock stood until its half-hour expiry, which meant the Tasks tab showed a run
 * still in flight that nothing would finish, while every scheduled attempt in that window returned
 * having done nothing.
 *
 * Found on `counterparties.classify`, which asked a model from the sixty-second `default` queue. The
 * task was wrong to be there and has moved; the stuck row was this job's to prevent, and would have
 * happened to any task slow enough.
 */
/** A run of the daily FX import still in flight, written under `$id` as a job writes its own. */
function runningRun(?string $id = null): TaskRun
{
    return app(TaskRunRecorder::class)->start(declaredTask('fx.import_daily'), TaskRunTrigger::SCHEDULED, null, [], $id);
}

it('records a failure when the worker kills the job', function (): void {
    $job = new RunOperationTask(declaredTask('fx.import_daily'), TaskRunTrigger::SCHEDULED, null);
    $run = runningRun($job->runId);

    $job->failed(new TimeoutExceededException());

    $run->refresh();

    expect($run->status)->toBe(TaskRunStatus::FAILED)
        ->and($run->finished_at)->not->toBeNull()
        ->and((string) $run->output)->toContain('TimeoutExceededException');
});

it('lets the next run take the lock the killed one was holding', function (): void {
    $lock = app(OperationRunLock::class);

    // The job took it and died without releasing: the token went with the process.
    expect($lock->acquire(declaredTask('fx.import_daily')))->not->toBeNull()
        ->and($lock->acquire(declaredTask('fx.import_daily')))->toBeNull();

    $job = new RunOperationTask(declaredTask('fx.import_daily'), TaskRunTrigger::SCHEDULED, null);
    $job->failed(new TimeoutExceededException());

    expect($lock->acquire(declaredTask('fx.import_daily')))->not->toBeNull();
});

it('leaves the lock alone when the caller owns it', function (): void {
    // A manual run arrives holding the lock its controller took. Forcing that one open would let a
    // second click through while the first is still going.
    $lock = app(OperationRunLock::class);
    $owner = $lock->acquire(declaredTask('fx.import_daily'));

    expect($owner)->not->toBeNull();

    $job = new RunOperationTask(declaredTask('fx.import_daily'), TaskRunTrigger::MANUAL, null, [], $owner);
    $job->failed(new TimeoutExceededException());

    expect($lock->acquire(declaredTask('fx.import_daily')))->toBeNull();
});

it('does nothing when there is no run to fail', function (): void {
    // A job killed before it ever started one, or a row somebody already resolved.
    $job = new RunOperationTask(declaredTask('fx.import_daily'), TaskRunTrigger::SCHEDULED, null);

    $job->failed(new TimeoutExceededException());

    expect(TaskRun::query()->count())->toBe(0);
});

it('fails only its own run, not another run of the task still in flight', function (): void {
    $job = new RunOperationTask(declaredTask('fx.import_daily'), TaskRunTrigger::SCHEDULED, null);
    $killed = runningRun($job->runId);
    $later = runningRun();   // started after, by another job, and working

    $job->failed(new TimeoutExceededException());

    expect($killed->refresh()->status)->toBe(TaskRunStatus::FAILED)
        ->and($later->refresh()->status)->toBe(TaskRunStatus::RUNNING);
});

it('fails the run and frees its lock the moment the worker dies mid-task', function (): void {
    $lock = app(OperationRunLock::class);
    $seen = [];

    // The command "dies": the worker's shutdown runs while the task is still executing.
    /** @var Kernel&Mockery\MockInterface $artisan */
    $artisan = Mockery::mock(Kernel::class);
    $artisan->shouldReceive('call')->andReturnUsing(function () use ($lock, &$seen): int {
        RunOperationTask::recordDeath();
        $run = TaskRun::query()->sole();
        $seen = ['status' => $run->status, 'output' => (string) $run->output, 'lockFree' => $lock->acquire(declaredTask('fx.import_daily')) !== null];

        return 0;
    });

    (new RunOperationTask(declaredTask('fx.import_daily'), TaskRunTrigger::SCHEDULED, null))
        ->handle($artisan, app(TaskRunRecorder::class), $lock, app(TaskModules::class));

    expect($seen['status'])->toBe(TaskRunStatus::FAILED)
        ->and($seen['output'])->toStartWith('Worker died:')
        ->and($seen['lockFree'])->toBeTrue();
});

it('does nothing at shutdown when no task is executing', function (): void {
    $run = runningRun();

    RunOperationTask::recordDeath();

    expect($run->refresh()->status)->toBe(TaskRunStatus::RUNNING);
});

it('tells the task\'s module that its run was ended from outside, and when that run began', function (): void {
    \Illuminate\Support\Facades\Event::fake([TaskRunAbandoned::class]);
    $job = new RunOperationTask(declaredTask('companies.import_onrc'), TaskRunTrigger::SCHEDULED, null);
    $run = app(TaskRunRecorder::class)->start(declaredTask('companies.import_onrc'), TaskRunTrigger::SCHEDULED, null, [], $job->runId);

    $job->failed(new TimeoutExceededException());

    \Illuminate\Support\Facades\Event::assertDispatched(TaskRunAbandoned::class, static fn (TaskRunAbandoned $event): bool => $event->taskKey === 'companies.import_onrc'
        && $event->module === 'companies'
        && $event->startedAt->equalTo($run->started_at)
        && $event->reason === 'TimeoutExceededException');
});

it('says nothing when there was no run left to end', function (): void {
    \Illuminate\Support\Facades\Event::fake([TaskRunAbandoned::class]);
    $job = new RunOperationTask(declaredTask('companies.import_onrc'), TaskRunTrigger::SCHEDULED, null);

    $job->failed(new TimeoutExceededException());

    \Illuminate\Support\Facades\Event::assertNotDispatched(TaskRunAbandoned::class);
});
