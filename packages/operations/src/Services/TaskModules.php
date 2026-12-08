<?php

declare(strict_types=1);

namespace Kern\Operations\Services;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Kern\Operations\Tasks\OperationTask;
use Kern\Operations\Tasks\TaskRegistry;

/**
 * Which tasks exist right now, and for whom — the one place the answer is given, so the schedule, the task
 * list, a run's history, a manual run and the topbar cannot disagree.
 *
 * A task of an optional module ({@see OperationTask::$module}) exists only while the module is switched on
 * (`<module>.enabled`, written at the server by the module's own command), and is seen only by someone holding
 * `<module>.view`. Everyone else gets the answer they would get for a task that does not exist: none.
 */
final readonly class TaskModules
{
    public function __construct(private ConfigRepository $config, private TaskRegistry $tasks)
    {
    }

    /**
     * The task named `$key` if it exists and `$user` may see it, otherwise null — so a task the caller may not
     * see answers exactly as one that does not exist, a 404, never a 403 that confirms it does.
     */
    public function findFor(string $key, ?Authorizable $user): ?OperationTask
    {
        $task = $this->tasks->find($key);

        return $task !== null && $this->canSee($task, $user) ? $task : null;
    }

    /** The task named `$key` if it is declared and its module is on — what may run, whoever asked. */
    public function find(string $key): ?OperationTask
    {
        $task = $this->tasks->find($key);

        return $task !== null && $this->isOn($task) ? $task : null;
    }

    public function isOn(OperationTask $task): bool
    {
        $module = $task->module;

        return $module === null || $this->config->get("{$module}.enabled") === true;
    }

    public function canSee(OperationTask $task, ?Authorizable $user): bool
    {
        $module = $task->module;

        if (! $this->isOn($task)) {
            return false;
        }

        return $module === null || ($user !== null && $user->can("{$module}.view"));
    }
}
