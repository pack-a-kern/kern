<?php

declare(strict_types=1);

use Kern\Companies\Enums\RunStatus;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Ingestion\IngestionLedger;
use Kern\Companies\Ingestion\RunResult;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Sources\DataGov\ResourceRef;

/** A published file as the catalogue describes it. */
function publishedFile(string $id, string $modified, ?int $size = 900, string $name = 'siruta.csv'): ResourceRef
{
    return new ResourceRef('ds', 'Dataset', $id, "https://data.gov.ro/dataset/ds/resource/{$id}/download/{$name}", 'csv', $modified, $size, $name, $name);
}

it('records a successful run with its resource and evidence', function (): void {
    $ledger = app(IngestionLedger::class);

    $run = $ledger->capture(
        SourceName::Siruta,
        fn (): RunResult => RunResult::wrote(42, publishedFile('res-1', '2026-08-11T11:42:48'), 'datagov/siruta/res-1/siruta.csv'),
    );

    expect($run->status)->toBe(RunStatus::Success)
        ->and($run->rows_written)->toBe(42)
        ->and($run->bytes)->toBe(900)
        ->and($run->resource_id)->toBe('res-1')
        ->and($run->resource_name)->toBe('siruta.csv')
        ->and($run->resource_url)->toBe('https://data.gov.ro/dataset/ds/resource/res-1/download/siruta.csv')
        ->and($run->evidence_key)->toBe('datagov/siruta/res-1/siruta.csv')
        ->and($run->finished_at)->not->toBeNull();
});

it('finds the last success for a given resource, not another of the same source', function (): void {
    $ledger = app(IngestionLedger::class);

    $ledger->capture(SourceName::Onrc, fn (): RunResult => RunResult::wrote(10, publishedFile('res-A', '2026-08-11T11:42:48'), 'k'));
    $ledger->capture(SourceName::Onrc, fn (): RunResult => RunResult::wrote(5, publishedFile('res-B', '2026-08-12T00:00:00'), 'k2'));

    expect($ledger->lastSuccessForResource(SourceName::Onrc, 'res-A')?->rows_written)->toBe(10)
        ->and($ledger->lastSuccessForResource(SourceName::Onrc, 'res-B')?->rows_written)->toBe(5)
        ->and($ledger->lastSuccessForResource(SourceName::Onrc, 'res-missing'))->toBeNull();
});

it('records a skipped-unchanged run', function (): void {
    $ledger = app(IngestionLedger::class);

    $run = $ledger->capture(SourceName::Siruta, fn (): RunResult => RunResult::skippedUnchanged(publishedFile('res-1', '2026-08-11T11:42:48')));

    expect($run->status)->toBe(RunStatus::SkippedUnchanged)
        ->and($run->rows_written)->toBe(0);
});

it('marks a run failed, keeps the error, and re-throws', function (): void {
    $ledger = app(IngestionLedger::class);

    expect(fn () => $ledger->capture(SourceName::Onrc, function (): RunResult {
        throw new RuntimeException('the download fell over');
    }))->toThrow(RuntimeException::class, 'the download fell over');

    $run = SourceRun::query()->where('source', 'onrc')->sole();

    expect($run->status)->toBe(RunStatus::Failed)
        ->and($run->message)->toBe('the download fell over')
        ->and($run->finished_at)->not->toBeNull();
});

it('a failed run is not treated as the last success', function (): void {
    $ledger = app(IngestionLedger::class);

    try {
        $ledger->capture(SourceName::Onrc, function (): RunResult {
            throw new RuntimeException('boom');
        });
    } catch (RuntimeException) {
        // expected
    }

    expect($ledger->lastSuccess(SourceName::Onrc))->toBeNull();
});

it('closes as failed a run the process ended in the middle of, saying why without PHP\'s own words', function (): void {
    $ledger = app(IngestionLedger::class);
    $seen = null;

    // What the shutdown function does when a fatal error ends the process mid-import: the work never returns.
    try {
        $ledger->capture(SourceName::SeapOpenData, function (SourceRun $run) use (&$seen): RunResult {
            IngestionLedger::closeInterrupted(['type' => E_ERROR, 'message' => 'Allowed memory size of 268435456 bytes exhausted in /var/packages/x.php']);
            $seen = SourceRun::query()->findOrFail($run->id);

            throw new RuntimeException('stop here');
        });
    } catch (RuntimeException) {
        // The work's own end, standing in for the process's.
    }

    expect($seen?->status)->toBe(RunStatus::Failed)
        ->and($seen?->message)->toBe(IngestionLedger::OUT_OF_MEMORY)
        ->and($seen?->finished_at)->not->toBeNull();
});

it('names a process that ended for another reason, and leaves a finished run alone', function (): void {
    $ledger = app(IngestionLedger::class);
    $seen = null;

    try {
        $ledger->capture(SourceName::Onrc, function (SourceRun $run) use (&$seen): RunResult {
            IngestionLedger::closeInterrupted(null);
            $seen = SourceRun::query()->findOrFail($run->id);

            throw new RuntimeException('stop here');
        });
    } catch (RuntimeException) {
        // As above.
    }
    expect($seen?->message)->toBe(IngestionLedger::ENDED);

    $done = $ledger->capture(SourceName::Siruta, fn (): RunResult => RunResult::wrote(1, publishedFile('res-1', '2026-08-11T11:42:48'), 'k'));
    IngestionLedger::closeInterrupted(['type' => E_ERROR, 'message' => 'Allowed memory size exhausted']);

    expect($done->fresh()?->status)->toBe(RunStatus::Success);
});

it('keeps a running import\'s row count to what it has read, so a screen sees it move', function (): void {
    $ledger = app(IngestionLedger::class);
    $seen = [];

    $run = $ledger->capture(SourceName::Onrc, function (SourceRun $run) use ($ledger, &$seen): RunResult {
        foreach ($ledger->counting($run, [[1, 2], [3, 4, 5], [6]]) as $batch) {
            // As the consumer takes each batch: the count is of the batches before it.
            $seen[] = SourceRun::query()->whereKey($run->id)->value('rows_written');
        }
        $seen[] = SourceRun::query()->whereKey($run->id)->value('rows_written');

        return RunResult::wrote(2, publishedFile('res-1', '2026-12-11T00:00:00'), 'datagov/onrc/res-1/od_firme.csv');
    });

    expect($seen)->toBe([0, 2, 5, 6])
        // It ends with what the work says it wrote, not what it read.
        ->and($run->refresh()->rows_written)->toBe(2);
});

it('closes the steps a task ended from outside left open, and only those', function (): void {
    $taskStarted = Carbon\CarbonImmutable::parse('2026-12-11 10:43:57');
    $row = static fn (string $status, string $at): SourceRun => SourceRun::query()->create([
        'source' => SourceName::Onrc->value, 'status' => $status, 'started_at' => $at,
        'finished_at' => $status === 'running' ? null : $at,
    ]);

    $before = $row('running', '2026-12-11 07:36:32');      // an older run's, not this task's
    $skipped = $row('skipped_unchanged', '2026-12-11 10:43:57');
    $firms = $row('running', '2026-12-11 10:43:57');

    expect(IngestionLedger::closeAbandoned($taskStarted))->toBe(1);

    expect($firms->refresh()->status)->toBe(RunStatus::Failed)
        ->and($firms->message)->toBe(IngestionLedger::STOPPED)
        ->and($firms->finished_at)->not->toBeNull()
        ->and($skipped->refresh()->status)->toBe(RunStatus::SkippedUnchanged)
        ->and($before->refresh()->status)->toBe(RunStatus::Running);
});

it('in the stopped worker, closes the runs that process opened and no other', function (): void {
    $other = SourceRun::query()->create(['source' => SourceName::Siruta->value, 'status' => 'running', 'started_at' => now()]);
    $seen = null;

    app(IngestionLedger::class)->capture(SourceName::Onrc, function (SourceRun $run) use (&$seen): RunResult {
        // The time limit fails the job here, in this process, before the worker is killed.
        IngestionLedger::closeAbandoned(Carbon\CarbonImmutable::parse('2000-01-01'));
        $seen = SourceRun::query()->whereKey($run->id)->value('status');

        return RunResult::wrote(1, publishedFile('res-1', '2026-12-11T00:00:00'), 'datagov/onrc/res-1/od_firme.csv');
    });

    expect($seen)->toBe(RunStatus::Failed)
        // Another's, though open since long before: not this process's to close.
        ->and($other->refresh()->status)->toBe(RunStatus::Running);
});
