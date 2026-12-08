<?php

declare(strict_types=1);

namespace Tests\Feature\Operations\DeclaredTasksTest;

use Carbon\CarbonImmutable;
use Cron\CronExpression;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Illuminate\Support\Facades\Exceptions;
use InvalidArgumentException;
use Kern\Operations\DataTransferObjects\ScheduledTaskDefinition;
use Kern\Operations\Enums\TaskRunStatus;
use Kern\Operations\Enums\TaskRunTrigger;
use Kern\Operations\Jobs\RunOperationTask;
use Kern\Operations\Models\TaskRun;
use Kern\Operations\Services\OperationRunLock;
use Kern\Operations\Services\ScheduledTaskRegistry;
use Kern\Operations\Services\TaskModules;
use Kern\Operations\Services\TaskRunRecorder;
use Kern\Operations\Tasks\OperationTask;
use Kern\Operations\Tasks\TaskRegistry;
use Laravel\Horizon\Contracts\JobRepository;
use Mockery;
use RuntimeException;

/*
 * Which tasks exist is what the installed packages declared while the application booted — and nothing else.
 * A key no package declares (a task since removed, a module not installed or switched off) runs nothing and
 * shows nothing; a failed task run is started again, never replayed.
 */

/** A task shaped like a real one, which no installed package declares. */
function undeclared(): OperationTask
{
    return new OperationTask(key: 'gone.task', command: 'kern:access:sync');
}

/** A queued payload as Horizon and `failed_jobs` keep it. */
function payloadOf(string $serializedCommand): string
{
    return (string) json_encode(['pushedAt' => '1765000000', 'data' => ['command' => $serializedCommand]]);
}

function payloadOfJob(OperationTask $task): string
{
    return payloadOf(serialize(new RunOperationTask($task, TaskRunTrigger::SCHEDULED, null)));
}

/** The same job as it was serialized before the engine moved packages: an enum, no key to read. */
function payloadFromBeforeTheMove(): string
{
    return payloadOf('O:47:"Kern\TaxRomania\Operations\Jobs\RunOperationTask":1:{s:4:"task";E:56:"Kern\TaxRomania\Operations\Enums\OperationTask:COMPANIES";}');
}

/** Horizon, holding one failed job whose payload is `$payload`. */
function horizonHolds(string $payload): void
{
    $horizon = Mockery::mock(JobRepository::class);
    $horizon->shouldReceive('countRecent')->andReturn(1);
    $horizon->shouldReceive('getRecent')->andReturn(collect([(object) [
        'id' => 'job-1', 'name' => RunOperationTask::class, 'queue' => 'default', 'connection' => 'redis',
        'status' => 'failed', 'payload' => $payload, 'failed_at' => '1765000100',
        'exception' => "RuntimeException: something private\n#0 /var/packages/…",
    ]]), collect());
    app()->instance(JobRepository::class, $horizon);
}

/** One failed job whose `failed_jobs` row holds `$payload` — and `queue:retry`, which must never be called. */
function failedJobsHold(string $payload): void
{
    $provider = Mockery::mock(FailedJobProviderInterface::class)->shouldIgnoreMissing();
    $provider->shouldReceive('find')->andReturn((object) ['uuid' => 'abc', 'payload' => $payload]);
    app()->instance(FailedJobProviderInterface::class, $provider);

    $artisan = Mockery::mock(app(Kernel::class))->makePartial();
    $artisan->shouldNotReceive('call')->with('queue:retry', Mockery::any());
    app()->instance(Kernel::class, $artisan);
}

it('times every scheduled task from a valid cron expression that is there', function (): void {
    // A schedule naming a config key that does not exist reads as null: a typo there would take a nightly
    // import off the clock. Every one must resolve, and be an expression the scheduler accepts.
    foreach (app(TaskRegistry::class)->all() as $task) {
        if ($task->schedule !== null) {
            $expression = config($task->schedule);

            expect($expression)->toBeString($task->key)
                ->and(is_string($expression) && CronExpression::isValidExpression($expression))->toBeTrue($task->key);
        }
    }
});

it('reports a schedule that is unset or mistyped, by name, and leaves only that task off the clock', function (?string $value): void {
    Exceptions::fake();
    config()->set('tax_romania.schedule.fx_import_daily', $value);

    $keys = array_map(
        static fn (ScheduledTaskDefinition $definition): string => $definition->task->key,
        app(ScheduledTaskRegistry::class)->schedulable(),
    );

    expect($keys)->not->toContain('fx.import_daily')->and($keys)->toContain('identity.prune_sessions');
    Exceptions::assertReported(
        static fn (InvalidArgumentException $e): bool => str_contains($e->getMessage(), 'tax_romania.schedule.fx_import_daily'),
    );
})->with([null, 'every night', '61 * * * *']);

it('runs nothing for a queued task no package declares', function (): void {
    /** @var Kernel&Mockery\MockInterface $artisan */
    $artisan = Mockery::mock(Kernel::class);
    $artisan->shouldNotReceive('call');

    expect(fn () => (new RunOperationTask(undeclared(), TaskRunTrigger::SCHEDULED, null))
        ->handle($artisan, app(TaskRunRecorder::class), app(OperationRunLock::class), app(TaskModules::class)))
        ->toThrow(RuntimeException::class)
        ->and(TaskRun::query()->count())->toBe(0);
});

it('runs nothing for a queued task whose module was switched off after it was queued', function (): void {
    $job = new RunOperationTask(declaredTask('companies.import_onrc'), TaskRunTrigger::SCHEDULED, null);
    config()->set('companies.enabled', false);

    /** @var Kernel&Mockery\MockInterface $artisan */
    $artisan = Mockery::mock(Kernel::class);
    $artisan->shouldNotReceive('call');

    expect(fn () => $job->handle($artisan, app(TaskRunRecorder::class), app(OperationRunLock::class), app(TaskModules::class)))
        ->toThrow(RuntimeException::class)
        ->and(TaskRun::query()->count())->toBe(0);
});

it('never runs two tasks that share a command at once', function (): void {
    // An import and its backfill write the same rows.
    $lock = app(OperationRunLock::class);

    expect($lock->acquire(declaredTask('companies.import_financials')))->not->toBeNull()
        ->and($lock->acquire(declaredTask('companies.backfill_financials')))->toBeNull();
});

it('frees the lock when the queue refuses a manual run', function (): void {
    $admin = settingsAdminUser();
    verifySession();

    $bus = Mockery::mock(app(Dispatcher::class))->makePartial();
    $bus->shouldReceive('dispatch')->andThrow(new RuntimeException('queue down'));
    app()->instance(Dispatcher::class, $bus);

    $this->actingAs($admin)->postJson('/api/v1/operations/tasks/access.sync/run')->assertServerError();

    expect(app(OperationRunLock::class)->acquire(declaredTask('access.sync')))->not->toBeNull();
});

it('keeps a run of a task no package declares out of everyone\'s activity', function (): void {
    $run = new TaskRun();
    $run->task_key = 'gone.task';
    $run->trigger = TaskRunTrigger::SCHEDULED;
    $run->status = TaskRunStatus::RUNNING;
    $run->started_at = CarbonImmutable::now('UTC');
    $run->save();

    $this->actingAs(settingsAdminUser())->getJson('/api/v1/operations/activity')
        ->assertOk()->assertDontSee('gone.task');
});

it('keeps the error of a task job off the Jobs screen when whose it was cannot be told', function (string $payload): void {
    horizonHolds($payload);

    $this->actingAs(settingsAdminUser())->getJson('/api/v1/operations/jobs')->assertOk()
        ->assertJsonPath('jobs.0.id', 'job-1')->assertJsonPath('jobs.0.exception', null);
})->with([
    'undeclared' => fn (): string => payloadOfJob(undeclared()),
    'queued before the move' => fn (): string => payloadFromBeforeTheMove(),
]);

it('still shows the error of a job that is not a task run', function (): void {
    horizonHolds(payloadOf('O:23:"App\Jobs\SomethingElse":0:{}'));

    $this->actingAs(settingsAdminUser())->getJson('/api/v1/operations/jobs')->assertOk()
        ->assertJsonPath('jobs.0.exception', 'RuntimeException: something private');
});

it('starts a failed task again from Tasks rather than replaying it', function (string $payload): void {
    failedJobsHold($payload);

    $this->actingAs(settingsAdminUser())->postJson('/api/v1/operations/failed-jobs/abc/retry')
        ->assertStatus(409)->assertJsonPath('reason', 'TASK_RUN_AGAIN_FROM_TASKS');
})->with([
    'declared' => fn (): string => payloadOfJob(declaredTask('access.sync')),
    'queued before the move' => fn (): string => payloadFromBeforeTheMove(),
]);

it('answers 404 to retrying a failed run of a task no package declares', function (): void {
    failedJobsHold(payloadOfJob(undeclared()));

    $this->actingAs(settingsAdminUser())->postJson('/api/v1/operations/failed-jobs/abc/retry')->assertNotFound();
});

it('answers 404 to pausing or reading a task no package declares', function (): void {
    $admin = settingsAdminUser();
    verifySession();

    $this->actingAs($admin)->putJson('/api/v1/operations/tasks/gone.task', ['enabled' => false])->assertNotFound();
    $this->actingAs($admin)->getJson('/api/v1/operations/tasks/gone.task/runs')->assertNotFound();
});
