<?php

declare(strict_types=1);

namespace Kern\Companies\Ingestion;

use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Kern\Companies\Enums\RunStatus;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Models\SourceRun;
use Throwable;

/**
 * Runs a unit of ingestion work under a ledger entry (ADR 0032): a row is opened `running`, then written
 * with the {@see RunResult} the work returns — or marked `failed`, keeping the error, if it throws. The
 * error is re-thrown so the watcher can isolate one source's failure without losing the others, while the
 * ledger still records what happened. To decide whether a download would change anything, the work asks
 * {@see lastSuccessForResource()} about the exact file it is looking at — a source that reads several files
 * is not misled by another of its files having just succeeded.
 */
final class IngestionLedger
{
    /**
     * @param  Closure(SourceRun): RunResult  $work  handed its own run, so what it writes can name the run it came from
     */
    public function capture(SourceName $source, Closure $work): SourceRun
    {
        $run = SourceRun::query()->create([
            'id' => (string) Str::orderedUuid(),
            'source' => $source->value,
            'status' => RunStatus::Running,
            'started_at' => Carbon::now(),
        ]);

        try {
            $result = $work($run);

            $run->update([
                'status' => $result->status,
                'resource_id' => $result->resource?->resourceId,
                'resource_name' => $result->resource?->fileName,
                'resource_url' => $result->resource?->url,
                'resource_modified_at' => $result->resource?->lastModified,
                'evidence_key' => $result->evidenceKey,
                'rows_written' => $result->rowsWritten,
                'bytes' => $result->bytes,
                'message' => $result->message,
                'finished_at' => Carbon::now(),
            ]);

            return $run;
        } catch (Throwable $e) {
            $run->update([
                'status' => RunStatus::Failed,
                'message' => $e->getMessage(),
                'finished_at' => Carbon::now(),
            ]);

            throw $e;
        }
    }

    /**
     * Record a run that could not start — the source offers nothing to read — as failed, so the miss shows on
     * the screen and not only in a log, and stop with it.
     */
    public function refuse(SourceName $source, string $message): never
    {
        $now = Carbon::now();

        SourceRun::query()->create([
            'id' => (string) Str::orderedUuid(),
            'source' => $source->value,
            'status' => RunStatus::Failed,
            'message' => $message,
            'started_at' => $now,
            'finished_at' => $now,
        ]);

        throw new ImportRefused($message);
    }

    public function lastSuccess(SourceName $source): ?SourceRun
    {
        return SourceRun::query()
            ->where('source', $source->value)
            ->where('status', RunStatus::Success)
            ->orderByDesc('started_at')
            ->first();
    }

    public function lastSuccessForResource(SourceName $source, string $resourceId): ?SourceRun
    {
        return SourceRun::query()
            ->where('source', $source->value)
            ->where('status', RunStatus::Success)
            ->where('resource_id', $resourceId)
            ->orderByDesc('started_at')
            ->first();
    }
}
