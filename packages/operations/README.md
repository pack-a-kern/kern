# kern/operations

The background tasks of an installation: which exist, when they run, whether they are paused, and what
each run did. Behind the Tasks and Jobs screens, the running-task indicator in the top bar and
`kern:operations:running`.

Core: every installation has it, whatever workspaces it runs (ADR 0034).

## A task is declared in code

Each package declares its own tasks from its service provider, as it declares its permissions:

```php
use Kern\Operations\Tasks\OperationTask;
use Kern\Operations\Tasks\TaskArgument;
use Kern\Operations\Tasks\TaskRegistry;

public function boot(TaskRegistry $tasks): void
{
    $tasks->register(
        new OperationTask(
            key: 'fx.import_daily',
            command: 'kern:fx:import-daily',
            schedule: 'tax_romania.schedule.fx_import_daily', // the config value holding its cron
        ),
        new OperationTask(
            key: 'fx.backfill_year',
            command: 'kern:fx:backfill',
            arguments: static fn (): array => [TaskArgument::integer('year', 'year', 2005, (int) date('Y'))],
            long: true, // its own queue, with the long timeout
        ),
    );
}
```

| Field | Means |
| --- | --- |
| `key` | `<area>.<action>`, lower case — the id in URLs, `task_runs.task_key` and `scheduled_tasks.key` |
| `command` | the artisan command it runs; a bare name, nothing else |
| `schedule` | the config key holding its cron expression; `null` = started by hand only |
| `module` | an optional module's config key (`companies`): the task exists only while `<module>.enabled`, and only for whoever holds `<module>.view` |
| `arguments` | what an operator may pass, each bounded: an integer range, a closed set, a date |
| `listed` | `false` keeps it off the Tasks screen (started from its own page, e.g. reading a law) |
| `readOnly` | it writes nothing |
| `long` | it reads a source's history: runs on `OPERATIONS_LONG_QUEUE` |

## Why it cannot be widened at runtime

What a task runs is code, and only code:

- The registry is **sealed once the application has booted**. A late `register()` throws.
- A key declared twice throws, so one package cannot replace another's command.
- A key must match `^[a-z_]+\.[a-z_]+$` and a command `^[a-z][a-z0-9-]*(:[a-z0-9-]+)+$` — no space, no
  option, nothing a shell could read.
- The database holds only *whether* a scheduled task runs (`scheduled_tasks.enabled`) and the run history;
  config only *when*. Neither names a command.
- The queued job carries the task's key only and looks it up again when it runs. A key no package
  declares any more runs nothing and fails.
- A task nobody may see — unknown, or a module that is off or not theirs — answers **404** on run, pause and
  history, and is left out of the activity indicator and of the Jobs screen's error lines.

Reading needs `operations.view`; running, pausing, retrying or forgetting a failed job needs `operations.run`
(both in the platform's access catalogue). Every manual run, pause, retry and dismissal is written to the audit chain; a failed task
run is not retried but started again from Tasks.

## Configuration

`config/operations.php`, every value in `.env.example`:

| Group | What it decides |
| --- | --- |
| `long_tasks` | the long queue's name and timeout |
| `activity` | the top-bar indicator's broadcast channel and poll interval |
| `scheduler` | the scheduler's heartbeat file and cache key, and how old it may get |
| `schedule` | the timezone every cron is read in; the core's own two crons |
| `runs` | the manual-run queue, the per-task lock, how much output a run keeps |

Other packages keep their tasks' crons in their own config (`tax_romania.schedule.*`,
`legislation.schedule.*`, `investments.schedule.*`, `companies.tasks.*`).

## Installing

```json
"require": { "kern/operations": "^1.0" }
```

It needs `kern/platform`, `kern/audit` and `laravel/horizon` (the Jobs screen reads it). `kern/notifications`
is listed only because Composer accepts a path package's `@dev` from the root alone; the platform uses it. The migrations (`task_runs`, `scheduled_tasks`) travel with the
package. The application registers the `permission` route middleware alias and names each scheduled
entry `operations:<key>` (`bootstrap/app.php`).

## Running its own suite

```
composer install
vendor/bin/pest
```

`tests/Unit` is the declarations as plain PHP. `tests/Integration` boots Laravel with the core and this
package and nothing else: the core's four tasks, its two schedules, the sealed registry, sign-in on every
endpoint.
