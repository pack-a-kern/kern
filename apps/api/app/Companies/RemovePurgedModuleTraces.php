<?php

declare(strict_types=1);

namespace App\Companies;

use Kern\Companies\CompaniesModule;
use Kern\Companies\Events\ModulePurged;
use Kern\TaxRomania\Operations\Enums\OperationTask;
use Kern\TaxRomania\Operations\Models\ScheduledTask;
use Kern\TaxRomania\Operations\Models\TaskRun;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * After `companies:purge` has removed the module's own tables and files, what it left in this installation's
 * tables goes too (ADR 0033 §3): its two permissions, with every grant of them, and its tasks' run history and
 * switches. The package knows neither table — this application joined them, so it is the one to part them.
 *
 * The audit chain keeps its lines: it is append-only, and what was done while the module existed stays said.
 */
final readonly class RemovePurgedModuleTraces
{
    public function __construct(private PermissionRegistrar $permissions)
    {
    }

    public function handle(ModulePurged $event): void
    {
        // Deleting the permission deletes its role and user grants with it (the pivot keys cascade).
        Permission::query()
            ->whereIn('name', [CompaniesModule::PERMISSION_VIEW, CompaniesModule::PERMISSION_MANAGE])
            ->get()
            ->each->delete();
        $this->permissions->forgetCachedPermissions();

        $tasks = array_map(
            static fn (OperationTask $task): string => $task->value,
            array_values(array_filter(OperationTask::cases(), static fn (OperationTask $task): bool => $task->module() === 'companies')),
        );

        TaskRun::query()->whereIn('task_key', $tasks)->delete();
        ScheduledTask::query()->whereIn('key', $tasks)->delete();
    }
}
