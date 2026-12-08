<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Kern\Operations\Http\Controllers\ForgetFailedJobController;
use Kern\Operations\Http\Controllers\RetryFailedJobController;
use Kern\Operations\Http\Controllers\RunOperationTaskController;
use Kern\Operations\Http\Controllers\ShowOperationsActivityController;
use Kern\Operations\Http\Controllers\ShowOperationsOverviewController;
use Kern\Operations\Http\Controllers\ShowQueueJobsController;
use Kern\Operations\Http\Controllers\ShowTaskRunsController;
use Kern\Operations\Http\Controllers\UpdateScheduledTaskController;

/*
 * Background operations — the Tasks and Jobs tabs of `/logs`.
 *
 * Two permissions, not one, and the split is deliberate: reading whether the nightly import
 * succeeded is something a support engineer needs, while starting an import, pausing the schedule,
 * or retrying a failed job both *change what the system does* and belong to a smaller
 * group. Both are distinct from `system.settings.manage`: "restart the
 * importer" and "change where taxpayer documents are sent for AI processing" are not the same
 * level of trust, and one permission covering both would grant the second to everyone who needs
 * the first.
 */
Route::prefix('v1/operations')->middleware(['auth:web'])->group(function (): void {
    Route::middleware('permission:operations.view')->group(function (): void {
        // Two listings rather than one feed, because they are two populations that never overlap:
        // a task reaches the queue wrapped in `RunOperationTask` and records its own outcome, so it
        // never appears among the failures, and no queued job ever appears in the run ledger.
        Route::get('/', ShowOperationsOverviewController::class);
        Route::get('tasks/{task}/runs', ShowTaskRunsController::class)->where('task', '[a-z_.]+');
        Route::get('jobs', ShowQueueJobsController::class);
        // The topbar's live indicator: the queues and the tasks running now. Light and polled, so it
        // is a read of its own rather than part of the heavier overview.
        Route::get('activity', ShowOperationsActivityController::class);
    });

    Route::middleware('permission:operations.run')->group(function (): void {
        // `{task}` and `{code}` are resolved against the declared tasks and an existing registry row
        // respectively, inside the controllers — the `where` clauses below only keep obviously
        // malformed paths from reaching them.
        Route::post('tasks/{task}/run', RunOperationTaskController::class)
            ->where('task', '[a-z_.]+')
            ->middleware('throttle:operator-calls-per-user');
        Route::put('tasks/{task}', UpdateScheduledTaskController::class)
            ->where('task', '[a-z_.]+');

        Route::post('failed-jobs/{uuid}/retry', RetryFailedJobController::class);
        Route::delete('failed-jobs/{uuid}', ForgetFailedJobController::class);

        // No route writes the official-source allowlist, deliberately. It is declared in
        // `config/sources.php`, and `Kern\Legislation\Repositories\
        // OfficialSourceRepository::resolve()` upserts `ext_official_sources` from that config on every
        // fetch — so a value written here would survive only until the next import, while
        // `AllowlistedHttpFetcher` never consulted the row in the first place. The screen renders
        // the allowlist read-only rather than offering a switch that reports a state it cannot hold.
    });
});
