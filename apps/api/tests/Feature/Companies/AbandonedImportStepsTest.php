<?php

declare(strict_types=1);

namespace Tests\Feature\Companies\AbandonedImportStepsTest;

use Illuminate\Queue\TimeoutExceededException;
use Kern\Companies\Enums\RunStatus;
use Kern\Companies\Ingestion\IngestionLedger;
use Kern\Companies\Models\SourceRun;
use Kern\Operations\Enums\TaskRunTrigger;
use Kern\Operations\Jobs\RunOperationTask;
use Kern\Operations\Services\TaskRunRecorder;

/**
 * A companies import stopped at its time limit used to leave its step reading "running, 0 rows" for ever: the worker
 * is killed, so the import's own clean-up never runs. The task's failure now closes the steps it had open.
 */
function stepStartedAt(string $at, string $status = 'running'): SourceRun
{
    return SourceRun::query()->create([
        'source' => 'onrc', 'status' => $status, 'started_at' => $at,
        'finished_at' => $status === 'running' ? null : $at,
    ]);
}

it('closes the import steps a killed companies task left running, saying why', function (): void {
    $this->travelTo('2026-12-11 10:43:57');
    $job = new RunOperationTask(declaredTask('companies.import_onrc'), TaskRunTrigger::SCHEDULED, null);
    app(TaskRunRecorder::class)->start(declaredTask('companies.import_onrc'), TaskRunTrigger::SCHEDULED, null, [], $job->runId);
    $earlier = stepStartedAt('2026-12-11 07:36:32');
    $states = stepStartedAt('2026-12-11 10:43:57', 'skipped_unchanged');
    $firms = stepStartedAt('2026-12-11 10:43:57');

    $this->travelTo('2026-12-11 11:43:57');
    $job->failed(new TimeoutExceededException());

    expect($firms->refresh()->status)->toBe(RunStatus::Failed)
        ->and($firms->message)->toBe(IngestionLedger::STOPPED)
        ->and($states->refresh()->status)->toBe(RunStatus::SkippedUnchanged)
        // Before this run began: not its step, and not this failure's to close.
        ->and($earlier->refresh()->status)->toBe(RunStatus::Running);
});

it('leaves the import steps alone when a task of another module is ended', function (): void {
    $job = new RunOperationTask(declaredTask('fx.import_daily'), TaskRunTrigger::SCHEDULED, null);
    app(TaskRunRecorder::class)->start(declaredTask('fx.import_daily'), TaskRunTrigger::SCHEDULED, null, [], $job->runId);
    $step = stepStartedAt(now()->toDateTimeString());

    $job->failed(new TimeoutExceededException());

    expect($step->refresh()->status)->toBe(RunStatus::Running);
});
