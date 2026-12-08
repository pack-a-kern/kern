<?php

declare(strict_types=1);

namespace App\Workspaces;

use Kern\Operations\Models\ScheduledTask;
use Kern\Operations\Models\TaskRun;
use Kern\Operations\Tasks\OperationTask;
use Kern\Platform\Access\Services\AccessCatalogue;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * What a purged workspace left in the core's tables, removed (ADR 0033 §3, ADR 0034 §3): its permissions, with
 * every grant of them, and its tasks' run history and switches. Its packages know neither table — this
 * application joined them, so it is the one to part them.
 *
 * The audit chain keeps its lines: it is append-only, and what was done while the workspace existed stays said.
 */
final readonly class RemoveWorkspaceTraces
{
    public function __construct(private PermissionRegistrar $registrar)
    {
    }

    /**
     * @param  list<string>  $permissions
     * @param  list<OperationTask>  $tasks
     * @param  list<string>  $roles  the roles only the workspace created
     */
    public function remove(array $permissions, array $tasks, array $roles = []): void
    {
        // Deleting the permission deletes its role and user grants with it (the pivot keys cascade), and deleting a
        // role, whoever held it.
        // Only those the catalogue created: a same-named one under another guard is not this workspace's.
        Permission::query()->where('guard_name', AccessCatalogue::GUARD)->whereIn('name', $permissions)->get()->each->delete();
        Role::query()->where('guard_name', AccessCatalogue::GUARD)->whereIn('name', $roles)->get()->each->delete();
        $this->registrar->forgetCachedPermissions();

        $keys = array_map(static fn (OperationTask $task): string => $task->key, $tasks);

        TaskRun::query()->whereIn('task_key', $keys)->delete();
        ScheduledTask::query()->whereIn('key', $keys)->delete();
    }
}
