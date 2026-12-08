<?php

declare(strict_types=1);

// Background operations — the Tasks and Jobs tabs of `/logs`. Everything an operator can tune about the
// scheduler and the run ledger lives here, so none of it is a literal buried in a service.
//
// What is deliberately *not* here: which commands may be run. Those are declared in code, each by the
// package that owns the command (`Kern\Operations\Tasks\TaskRegistry`) — a config file is data, and
// data that names an artisan command to execute is a remote-code-execution surface. Config decides
// *when* a known task runs, each package in its own config; code decides *what* the known tasks are.
return [

    /*
     * The queue for the tasks that read a source's history (`OperationTask::$long`), and how long
     * one may run.
     *
     * The `default` queue's worker stops a job at sixty seconds, which suits every other task, and a
     * bank backfill — one ECB list a month since 2017 — or a year of exchange rates does not finish in
     * one: both were stopped there, the backfill with nothing to show for it. Their own queue, one
     * worker, keeps a slow task from holding up the quick ones. Horizon's supervisor for it and the
     * queue connection's `retry_after` read the same two variables (apps/api/config).
     */
    'long_tasks' => [
        'queue' => env('OPERATIONS_LONG_QUEUE', 'operations-long'),
        'timeout_seconds' => (int) env('OPERATIONS_LONG_QUEUE_TIMEOUT_SECONDS', 1800),
    ],

    /*
     * The topbar's queue-activity indicator (`ShowOperationsActivityController`,
     * `OperationsActivityChanged`). The private channel a "look again" nudge is broadcast on — the
     * same one `routes/channels.php` authorizes for `operations.view`; empty broadcasts nowhere, and
     * the indicator falls back to polling only. How long the indicator waits before asking again when
     * no nudge came, in milliseconds — the socket may be down, or a backlog may be draining with no
     * task opening or closing to nudge it.
     */
    'activity' => [
        'broadcast_channel' => (string) env('OPERATIONS_ACTIVITY_CHANNEL', 'operations'),
        'poll_after_ms' => (int) env('OPERATIONS_ACTIVITY_POLL_AFTER_MS', 8000),
    ],

    // The scheduler beats twice a minute into two different places, because two audiences ask the
    // question for different reasons and must fail independently.
    'scheduler' => [
        // 1. The file, for `docker/php/scheduler-healthcheck.php` — the container's own liveness.
        //    `/tmp` rather than `storage/`: a liveness marker must not outlive the process that
        //    writes it, and `/tmp` is the only path this hardened image lets the runtime user
        //    write to. This is deliberately a *local* signal: a healthcheck that went red because
        //    Redis was down would restart a scheduler that is working perfectly.
        'heartbeat_path' => env('OPERATIONS_HEARTBEAT_PATH', '/tmp/scheduler-heartbeat'),

        // 2. The cache key, for the operations screen — which is rendered by the `app` container,
        //    a different container with its own tmpfs. It cannot see the file above at all, so
        //    without this the screen reports a healthy scheduler as stalled. The cache is the one
        //    channel both containers already share.
        'heartbeat_cache_key' => env('OPERATIONS_HEARTBEAT_CACHE_KEY', 'operations:scheduler-heartbeat'),
        // Long enough that the age is still reportable well after a stall began — an expired key
        // can only say "stalled", while a stored timestamp can say "stalled for six hours".
        'heartbeat_cache_ttl_seconds' => (int) env('OPERATIONS_HEARTBEAT_CACHE_TTL_SECONDS', 86400),

        // Three missed minutes. One missed tick is a slow container, not an outage.
        'heartbeat_max_age_seconds' => (int) env('OPERATIONS_HEARTBEAT_MAX_AGE_SECONDS', 180),
    ],

    // The timezone every task's cron expression is read in, and the timing of the tasks this package declares
    // for the application itself. Editable by an operator through env, and reviewable in one place — never
    // through a text field on the administration screen, where a typo silently stops a job forever with no
    // error anywhere. Every other package keeps its tasks' timing in its own config.
    'schedule' => [
        'timezone' => env('OPERATIONS_SCHEDULE_TIMEZONE', 'Europe/Bucharest'),
        // Hourly, at a quiet minute. A row whose session has expired is already unusable, so the
        // only thing being bought is a device list that stops naming it — and an hour of a stale
        // name misleads nobody into anything.
        'identity_prune_sessions' => env('OPERATIONS_CRON_IDENTITY_PRUNE_SESSIONS', '40 * * * *'),
        // Every five minutes: the longest a down service goes unannounced to the administrators.
        'system_health_watch' => env('OPERATIONS_CRON_SYSTEM_HEALTH_WATCH', '*/5 * * * *'),
    ],

    'runs' => [
        // A manual run is dispatched onto this queue rather than run inside the HTTP request:
        // every task here takes minutes.
        'queue' => env('OPERATIONS_RUN_QUEUE', 'default'),
        // How long the per-task lock is held while a run is in flight, so a double-click cannot
        // start two imports over the same day. Longer than the slowest task, and self-expiring so
        // a crashed worker cannot wedge a task permanently.
        'lock_seconds' => (int) env('OPERATIONS_RUN_LOCK_SECONDS', 1800),
        // Hard cap on how much of a command's console output is stored on the run row. The output
        // is an operator diagnostic, not a log store.
        'max_output_bytes' => (int) env('OPERATIONS_RUN_MAX_OUTPUT_BYTES', 4000),
    ],

];
