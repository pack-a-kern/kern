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
    /** What the process says when it ends with a run still open, by the cause PHP reports. */
    public const OUT_OF_MEMORY = 'The import ran out of memory and stopped before finishing.';

    public const ENDED = 'The import process ended before finishing.';

    /** @var array<string, SourceRun> the runs open in this process, by id */
    private static array $open = [];

    private static bool $watching = false;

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

        self::watch($run);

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
        } finally {
            unset(self::$open[$run->id]);
        }
    }

    /**
     * Close, as failed, every run this process opened and did not finish — called as the process ends.
     *
     * A fatal error does not throw: running out of memory, or a fatal anywhere, ends the process where it stands,
     * and neither the `catch` nor the `finally` above runs. The run stayed `running` for ever, an import nothing was
     * doing — on 2026-12-08 a contracts report too large for one slice left one so. A shutdown function still runs
     * then. Not after a SIGKILL (a worker's timeout): nothing in the process runs after that.
     *
     * The message is ours, not PHP's: the fatal's own names a file on the server.
     *
     * @param  array{type?: int, message?: string}|null  $error  what `error_get_last()` reports
     */
    public static function closeInterrupted(?array $error): void
    {
        if (self::$open === []) {
            return;
        }

        if (str_contains($error['message'] ?? '', 'Allowed memory size')) {
            // The limit is still the one that was reached: room for the few queries below.
            ini_set('memory_limit', (string) (memory_get_usage() + 32 * 1024 * 1024));
        }

        $message = str_contains($error['message'] ?? '', 'Allowed memory size') ? self::OUT_OF_MEMORY : self::ENDED;

        foreach (self::$open as $id => $run) {
            unset(self::$open[$id]);

            try {
                SourceRun::query()->whereKey($id)->where('status', RunStatus::Running)
                    ->update(['status' => RunStatus::Failed, 'message' => $message, 'finished_at' => Carbon::now()]);
            } catch (Throwable) {
                // The database may be what failed. Nothing is left to tell, and a shutdown function must not throw.
            }
        }
    }

    /** Remember a run as open, and — once per process — ask to be told when the process ends. */
    private static function watch(SourceRun $run): void
    {
        self::$open[$run->id] = $run;

        if (! self::$watching) {
            self::$watching = true;
            register_shutdown_function(static function (): void {
                self::closeInterrupted(error_get_last());
            });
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
