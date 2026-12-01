<?php

declare(strict_types=1);

use Kern\Companies\Enums\RunStatus;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Ingestion\IngestionLedger;
use Kern\Companies\Ingestion\RunResult;
use Kern\Companies\Models\SourceRun;

it('records a successful run with its resource and evidence', function (): void {
    $ledger = app(IngestionLedger::class);

    $run = $ledger->capture(
        SourceName::Siruta,
        fn (?SourceRun $last): RunResult => RunResult::wrote(42, 900, 'res-1', '2026-08-11T11:42:48', 'datagov/siruta/res-1/siruta.csv'),
    );

    expect($run->status)->toBe(RunStatus::Success)
        ->and($run->rows_written)->toBe(42)
        ->and($run->bytes)->toBe(900)
        ->and($run->resource_id)->toBe('res-1')
        ->and($run->evidence_key)->toBe('datagov/siruta/res-1/siruta.csv')
        ->and($run->finished_at)->not->toBeNull();
});

it('hands the work the last successful run so it can skip an unchanged file', function (): void {
    $ledger = app(IngestionLedger::class);

    $ledger->capture(SourceName::Siruta, fn (?SourceRun $last): RunResult => RunResult::wrote(10, 1, 'res-1', '2026-08-11T11:42:48', 'k'));

    $seen = null;
    $run = $ledger->capture(SourceName::Siruta, function (?SourceRun $last) use (&$seen): RunResult {
        $seen = $last;

        return RunResult::skippedUnchanged('res-1', '2026-08-11T11:42:48');
    });

    expect($seen)->not->toBeNull()
        ->and($seen->resource_id)->toBe('res-1')
        ->and($run->status)->toBe(RunStatus::SkippedUnchanged)
        ->and($run->rows_written)->toBe(0);
});

it('marks a run failed, keeps the error, and re-throws', function (): void {
    $ledger = app(IngestionLedger::class);

    expect(fn () => $ledger->capture(SourceName::Onrc, function (?SourceRun $last): RunResult {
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
