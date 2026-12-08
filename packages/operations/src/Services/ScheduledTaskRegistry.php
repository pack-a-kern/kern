<?php

declare(strict_types=1);

namespace Kern\Operations\Services;

use Cron\CronExpression;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use InvalidArgumentException;
use Kern\Operations\DataTransferObjects\ScheduledTaskDefinition;
use Kern\Operations\Models\ScheduledTask;
use Kern\Operations\Tasks\OperationTask;
use Kern\Operations\Tasks\TaskRegistry;
use Throwable;

/**
 * Resolves every operation task into the form both the scheduler and the administration screen
 * need: code-declared identity, configured timing, database-held on/off switch.
 *
 * The three sources are separated on purpose, and the separation is the security property:
 *
 *  - *which* tasks exist — {@see TaskRegistry}, declared in code by the installed packages and sealed
 *    once the application has booted, so no database row can ever name a command to execute;
 *  - *when* they run — the config value each task names ({@see OperationTask::$schedule}), in its
 *    package's config and env-overridable, so retiming is an operator action and not a code change,
 *    but still not a text field on a web form;
 *  - *whether* they run — `scheduled_tasks.enabled`, the one runtime-mutable bit.
 *
 * {@see self::schedulable()} is called by `bootstrap/app.php` on **every scheduler tick** — the
 * `scheduler` container runs `schedule:work`, which spawns a fresh `schedule:run` each minute, so
 * the closure re-evaluates and a toggle takes effect within a minute with no container restart.
 * That is also why it must never throw: if the database is briefly unreachable, the schedule
 * closure would abort and *nothing* would run, including the heartbeat that reports the scheduler
 * healthy. It therefore falls back to the code-declared defaults and reports the failure, rather
 * than taking the whole scheduler down with the database.
 */
final readonly class ScheduledTaskRegistry
{
    public function __construct(private ConfigRepository $config, private TaskModules $modules, private TaskRegistry $tasks)
    {
    }

    /**
     * Every task that exists right now, scheduled or manual-only, with its current state — a switched-off
     * module's tasks are left out, so they are neither listed nor scheduled.
     *
     * @return list<ScheduledTaskDefinition>
     */
    public function all(): array
    {
        $enabled = $this->enabledFlags();

        return array_map(
            fn (OperationTask $task): ScheduledTaskDefinition => new ScheduledTaskDefinition(
                task: $task,
                cronExpression: $this->cronExpressionFor($task),
                timezone: $this->timezone(),
                enabled: $enabled[$task->key] ?? true,
            ),
            array_values(array_filter($this->tasks->all(), $this->modules->isOn(...))),
        );
    }

    /**
     * The subset the scheduler should register right now — declared schedulable, configured with a
     * timing, and not paused.
     *
     * @return list<ScheduledTaskDefinition>
     */
    public function schedulable(): array
    {
        return array_values(array_filter(
            $this->all(),
            static fn (ScheduledTaskDefinition $definition): bool => $definition->isScheduled() && $definition->enabled,
        ));
    }

    public function find(OperationTask $task): ScheduledTaskDefinition
    {
        return new ScheduledTaskDefinition(
            task: $task,
            cronExpression: $this->cronExpressionFor($task),
            timezone: $this->timezone(),
            enabled: $this->enabledFlags()[$task->key] ?? true,
        );
    }

    /** Turn a task on or off. Takes effect on the next scheduler tick, within a minute. */
    public function setEnabled(OperationTask $task, bool $enabled, ?string $actorId): void
    {
        ScheduledTask::query()->updateOrCreate(
            ['key' => $task->key],
            ['enabled' => $enabled, 'updated_by' => $actorId],
        );
    }

    /**
     * @return array<string, bool>
     */
    private function enabledFlags(): array
    {
        try {
            /** @var array<string, bool> $flags */
            $flags = ScheduledTask::query()->pluck('enabled', 'key')->all();

            return $flags;
        } catch (Throwable $exception) {
            // See the class docblock: a scheduler that dies because the database blinked is worse
            // than one that keeps running its code-declared defaults for a minute.
            report($exception);

            return [];
        }
    }

    private function cronExpressionFor(OperationTask $task): ?string
    {
        if ($task->schedule === null) {
            return null;
        }

        $expression = $this->config->get($task->schedule);

        // Blank is an operator taking the task off the clock. Unset is a missing line in the environment: the task
        // is not scheduled either, but that is said, by name, rather than left for someone to notice.
        if ($expression === '') {
            return null;
        }

        if (! is_string($expression)) {
            report(new InvalidArgumentException("{$task->schedule} is not set; {$task->key} is not scheduled."));

            return null;
        }

        // A mistyped expression is dropped and reported, not handed to the scheduler, where it would throw at
        // tick time and stop every task that minute — the heartbeat included.
        if (! CronExpression::isValidExpression($expression)) {
            report(new InvalidArgumentException("{$task->schedule} is not a cron expression; {$task->key} is not scheduled."));

            return null;
        }

        return $expression;
    }

    private function timezone(): string
    {
        $timezone = $this->config->get('operations.schedule.timezone');

        return is_string($timezone) && $timezone !== '' ? $timezone : 'UTC';
    }
}
