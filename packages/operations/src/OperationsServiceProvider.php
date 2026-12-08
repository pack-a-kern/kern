<?php

declare(strict_types=1);

namespace Kern\Operations;

use Illuminate\Support\ServiceProvider;
use Kern\Operations\Console\ListRunningTasksCommand;
use Kern\Operations\Tasks\OperationTask;
use Kern\Operations\Tasks\TaskRegistry;
use Kern\Platform\Routing\PackageRoutes;

/**
 * The background-operations engine, wired by requiring it: the run ledger and the schedule switches, the
 * Tasks and Jobs endpoints, the task registry every installed package declares its tasks into, and the
 * tasks of the application's core — the audit chain, the access tables, sessions and service health.
 */
final class OperationsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/operations.php', 'operations');

        // One registry for the whole process: every package's provider declares into it while booting.
        $this->app->singleton(TaskRegistry::class);
    }

    public function boot(TaskRegistry $tasks): void
    {
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        $this->loadTranslationsFrom(__DIR__ . '/../lang', 'operations');

        PackageRoutes::load(__DIR__ . '/../routes/api.php');

        $tasks->register(...self::coreTasks());

        // Every provider has booted, so every installed package has declared its tasks: from here on the set
        // is closed, and nothing a request or a job does can add a command to it.
        $this->app->booted($tasks->seal(...));

        if ($this->app->runningInConsole()) {
            $this->commands([ListRunningTasksCommand::class]);
            $this->publishes([__DIR__ . '/../config/operations.php' => config_path('operations.php')], 'operations-config');
        }
    }

    /**
     * The core's own tasks. Declared here rather than by `kern/audit` and `kern/platform`, which own the
     * commands: this package requires them, so they cannot require it back.
     *
     * @return list<OperationTask>
     */
    private static function coreTasks(): array
    {
        return [
            // Walk every audit chain and recompute every hash (BLUEPRINT.md §4.8). Exit code 1 on a broken
            // chain is the whole contract: the run ledger records the failure from it.
            new OperationTask(key: 'audit.verify_chains', command: 'kern:audit:verify', readOnly: true),
            // Project `config/access.php` onto the permission tables (ADR 0014).
            new OperationTask(key: 'access.sync', command: 'kern:access:sync'),
            // Forget the sessions that have expired, so a device list stops naming them.
            new OperationTask(
                key: 'identity.prune_sessions',
                command: 'kern:identity:prune-sessions',
                schedule: 'operations.schedule.identity_prune_sessions',
            ),
            // Tell the administrators when a service goes down, and when it comes back.
            new OperationTask(
                key: 'system.health_watch',
                command: 'kern:health:watch',
                schedule: 'operations.schedule.system_health_watch',
                readOnly: true,
            ),
        ];
    }
}
