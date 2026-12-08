<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use App\Workspaces\LoadedWorkspaces;

/*
 * The core's packages — platform, audit, notifications, operations — are discovered from Composer and always
 * registered. A workspace's packages are not (`dont-discover` in composer.json): they are registered here, and
 * only for the workspaces this installation runs (ADR 0034), so one it does not run loads nothing at all.
 *
 * Read here, once, after the configuration and before any provider (`Illuminate\Foundation\Bootstrap\
 * RegisterProviders` requires this file between the two). The answer is kept in the container, so everything
 * later asks the same one.
 */
// The purge command's process is told apart by its first argument — the command, exactly as workspace.sh runs it — so
// a queue worker or the scheduler, console processes too, never loads a workspace to purge.
$workspaces = LoadedWorkspaces::read(
    app('config'),
    app()->runningInConsole() && is_array($_SERVER['argv'] ?? null) && ($_SERVER['argv'][1] ?? null) === LoadedWorkspaces::PURGE_COMMAND,
);
app()->instance(LoadedWorkspaces::class, $workspaces);

return [
    AppServiceProvider::class,
    ...$workspaces->providers(),
];
