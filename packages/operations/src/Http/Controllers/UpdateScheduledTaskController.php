<?php

declare(strict_types=1);

namespace Kern\Operations\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Kern\Audit\DataTransferObjects\AuditEventInput;
use Kern\Audit\Services\AuditChainService;
use Kern\Operations\Services\ScheduledTaskRegistry;
use Kern\Operations\Services\TaskModules;

/**
 * `PUT /api/v1/operations/tasks/{task}` — pause or resume a scheduled task.
 *
 * `enabled` is the only field this endpoint accepts, and that is the design rather than an
 * unfinished version of it. The command is the task's declaration in code (`OperationTask`) and the
 * timing is its package's config (env-overridable); a body that could set either would make this a
 * remote-code-execution surface or a way to silently stop a job forever with a mistyped cron
 * expression. Neither is reachable from here.
 *
 * Refused for a task the code does not declare schedulable: pausing something that was never on
 * the schedule would store a flag nothing reads, and the screen would then show a switch that does
 * nothing.
 *
 * Takes effect within a minute — `schedule:work` re-evaluates the schedule closure on every tick.
 */
final class UpdateScheduledTaskController
{
    public function __invoke(
        Request $request,
        string $task,
        ScheduledTaskRegistry $registry,
        AuditChainService $audit,
        TaskModules $modules,
    ): JsonResponse {
        $operation = $modules->findFor($task, $request->user());
        abort_if($operation === null, 404);
        abort_unless($operation->isScheduled(), 422, __('operations::operations.not_scheduled'));

        $validated = $request->validate(['enabled' => ['required', 'boolean']]);
        $enabled = (bool) $validated['enabled'];

        $before = $registry->find($operation)->enabled;

        $actorKey = $request->user()?->getKey();
        $actorId = is_scalar($actorKey) ? (string) $actorKey : null;

        $registry->setEnabled($operation, $enabled, $actorId);

        $audit->record(AuditEventInput::occurringNow(
            subjectId: null,
            actorId: $actorId,
            eventType: 'SCHEDULED_TASK_TOGGLED',
            resourceType: 'operation_task',
            resourceId: $operation->key,
            payloadHash: $audit->hashPayload(['before' => $before, 'after' => $enabled]),
        ));

        return response()->json(['task' => $operation->key, 'enabled' => $enabled]);
    }
}
