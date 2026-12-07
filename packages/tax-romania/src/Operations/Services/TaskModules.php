<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Operations\Services;

use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Kern\TaxRomania\Operations\Enums\OperationTask;

/**
 * Which tasks exist right now, and for whom — the one place the answer is given, so the schedule, the task
 * list, a run's history, a manual run and the topbar cannot disagree.
 *
 * A task of an optional module ({@see OperationTask::module()}) exists only while the module is switched on
 * (`<module>.enabled`, written at the server by the module's own command), and is seen only by someone holding
 * `<module>.view`. Everyone else gets the answer they would get for a task that does not exist: none.
 */
final readonly class TaskModules
{
    public function __construct(private ConfigRepository $config)
    {
    }

    public function isOn(OperationTask $task): bool
    {
        $module = $task->module();

        return $module === null || $this->config->get("{$module}.enabled") === true;
    }

    public function canSee(OperationTask $task, ?Authorizable $user): bool
    {
        $module = $task->module();

        if (! $this->isOn($task)) {
            return false;
        }

        return $module === null || ($user !== null && $user->can("{$module}.view"));
    }
}
