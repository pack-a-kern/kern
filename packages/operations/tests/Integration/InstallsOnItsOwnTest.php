<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;
use Kern\Operations\DataTransferObjects\ScheduledTaskDefinition;
use Kern\Operations\Services\ScheduledTaskRegistry;
use Kern\Operations\Tasks\OperationTask;
use Kern\Operations\Tasks\TaskRegistry;

/**
 * The engine with the core and nothing else: its tables, its endpoints behind sign-in, and exactly the
 * core's own tasks — no taxpayer's, no module's.
 */
it('creates the run ledger and the schedule switches', function (): void {
    expect(Schema::hasTable('task_runs'))->toBeTrue()
        ->and(Schema::hasTable('scheduled_tasks'))->toBeTrue()
        ->and(Schema::hasTable('tax_subjects'))->toBeFalse();
});

it('declares the core\'s tasks and nothing else', function (): void {
    expect(array_map(static fn (OperationTask $task): string => $task->key, app(TaskRegistry::class)->all()))
        ->toBe(['audit.verify_chains', 'access.sync', 'identity.prune_sessions', 'system.health_watch']);
});

it('schedules the core\'s timed tasks from its own config', function (): void {
    $scheduled = array_map(
        static fn (ScheduledTaskDefinition $definition): array => [$definition->task->key, $definition->cronExpression],
        app(ScheduledTaskRegistry::class)->schedulable(),
    );

    expect($scheduled)->toBe([
        ['identity.prune_sessions', config('operations.schedule.identity_prune_sessions')],
        ['system.health_watch', config('operations.schedule.system_health_watch')],
    ]);
});

it('closes the registry once the application has booted', function (): void {
    expect(fn () => app(TaskRegistry::class)->register(new OperationTask(key: 'late.task', command: 'kern:late')))
        ->toThrow(LogicException::class)
        ->and(app(TaskRegistry::class)->find('late.task'))->toBeNull();
});

it('answers nobody who has not signed in', function (string $method, string $uri): void {
    $this->json($method, $uri)->assertUnauthorized();
})->with([
    ['GET', '/api/v1/operations'],
    ['GET', '/api/v1/operations/activity'],
    ['GET', '/api/v1/operations/jobs'],
    ['GET', '/api/v1/operations/tasks/access.sync/runs'],
    ['POST', '/api/v1/operations/tasks/access.sync/run'],
    ['PUT', '/api/v1/operations/tasks/identity.prune_sessions'],
    ['POST', '/api/v1/operations/failed-jobs/00000000-0000-0000-0000-000000000000/retry'],
    ['DELETE', '/api/v1/operations/failed-jobs/00000000-0000-0000-0000-000000000000'],
]);
