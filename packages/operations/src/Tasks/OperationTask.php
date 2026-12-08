<?php

declare(strict_types=1);

namespace Kern\Operations\Tasks;

use Closure;
use InvalidArgumentException;

/**
 * One background operation an administrator may run or pause from the Tasks tab of `/logs`.
 *
 * Declared in code, by the package that owns the command, from its service provider
 * ({@see TaskRegistry::register()}) — never read from a table or a config array. That is the security
 * property this class exists for: a row or a config value naming the artisan command to execute is
 * remote code execution behind an administration form, since `kern:fx:import-daily` and `migrate:fresh`
 * are both strings. Adding a runnable task is a code change and a code review, exactly like adding a
 * route, and the registry is sealed once the application has booted.
 *
 * *When* a scheduled task runs is not decided here either: `$schedule` names the config value holding
 * its cron expression, in the owning package's config, so an operator retimes it through env. Whether
 * it runs at all is `scheduled_tasks.enabled`, the single runtime switch.
 */
final readonly class OperationTask
{
    /** `<area>.<action>`, as stored in `task_runs.task_key` and `scheduled_tasks.key`, and as routed. Unanchored. */
    public const string KEY_PATTERN = '[a-z_]+\.[a-z_]+';

    /** Both columns are `string(64)`: a longer key would be declared fine and refused at its first run. */
    private const int KEY_MAX_LENGTH = 64;

    /** An artisan command's name: never options, spaces or anything a shell could read. */
    private const string COMMAND = '/^[a-z][a-z0-9-]*(:[a-z0-9-]+)+$/';

    /** @var (Closure(): list<TaskArgument>)|null */
    private ?Closure $arguments;

    /**
     * @param  string  $key  The task's stable identity.
     * @param  string  $command  The artisan command it executes.
     * @param  string|null  $schedule  The config key of its cron expression; null for a task run only by hand.
     * @param  string|null  $module  The optional module it belongs to, or null for the application's own
     *                               ({@see \Kern\Operations\Services\TaskModules}).
     * @param  (Closure(): list<TaskArgument>)|null  $arguments  What an operator must supply, described when
     *                                                           asked so a bound such as "this year" stays right.
     * @param  bool  $listed  Whether the Tasks tab offers it; one started from its own screen is not.
     * @param  bool  $readOnly  Whether running it leaves the database as it was — shown, so an operator knows.
     * @param  bool  $long  Whether it reads a source's history and so runs on the long-task queue.
     */
    public function __construct(
        public string $key,
        public string $command,
        public ?string $schedule = null,
        public ?string $module = null,
        ?Closure $arguments = null,
        public bool $listed = true,
        public bool $readOnly = false,
        public bool $long = false,
    ) {
        if (strlen($key) > self::KEY_MAX_LENGTH || preg_match('/^' . self::KEY_PATTERN . '$/', $key) !== 1) {
            throw new InvalidArgumentException("A task key is <area>.<action> in lower case; \"{$key}\" is not.");
        }

        if (preg_match(self::COMMAND, $command) !== 1) {
            throw new InvalidArgumentException("Task {$key} must name an artisan command, not \"{$command}\".");
        }

        $this->arguments = $arguments;
    }

    /** Whether the scheduler may run it; a task without a schedule is still runnable by hand. */
    public function isScheduled(): bool
    {
        return $this->schedule !== null;
    }

    /**
     * The typed, bounded values an operator must supply. There is no free-text argument, so no operator
     * input ever reaches a shell.
     *
     * @return list<TaskArgument>
     */
    public function arguments(): array
    {
        return $this->arguments === null ? [] : ($this->arguments)();
    }
}
