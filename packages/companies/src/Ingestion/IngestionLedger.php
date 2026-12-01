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
 * ledger still records what happened. The work is handed the last successful run so it can compare the
 * published file's timestamp and skip a download that would change nothing.
 */
final class IngestionLedger
{
    /**
     * @param  Closure(?SourceRun): RunResult  $work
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
            $result = $work($this->lastSuccess($source));

            $run->update([
                'status' => $result->status,
                'resource_id' => $result->resourceId,
                'resource_modified_at' => $result->resourceModifiedAt,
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

    public function lastSuccess(SourceName $source): ?SourceRun
    {
        return SourceRun::query()
            ->where('source', $source->value)
            ->where('status', RunStatus::Success)
            ->orderByDesc('started_at')
            ->first();
    }
}
