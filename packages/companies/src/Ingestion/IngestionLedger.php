<?php

declare(strict_types=1);

namespace Kern\Companies\Ingestion;

use Carbon\CarbonInterface;
use Closure;
use Generator;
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

    public const STOPPED = 'The import was stopped before finishing: its task reached its time limit, or its worker was restarted.';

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
     * The batches as they come, the run's row count kept to what has been read so far: a register takes minutes to
     * load, and a run that says "0 rows" for all of them cannot be told from one that hangs. Written past the batch
     * just handed on, and outside any transaction of the work's ({@see SnapshotSync} and {@see
     * \Kern\Companies\Sources\Onrc\CompanyMerge} copy before theirs), so a screen sees it at once. The count the
     * run ends with is the work's own ({@see RunResult}): what it wrote, not what it read.
     *
     * @template TBatch of array
     *
     * @param  iterable<TBatch>  $batches
     * @return Generator<int, TBatch>
     */
    public function counting(SourceRun $run, iterable $batches): Generator
    {
        $read = 0;

        foreach ($batches as $batch) {
            yield $batch;

            $read += count($batch);
            SourceRun::query()->whereKey($run->id)->where('status', RunStatus::Running)->update(['rows_written' => $read]);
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

    /**
     * Close, as failed, the runs a task ended from outside left open ({@see self::STOPPED}). A worker stopped at its
     * time limit is killed, so neither the `catch` above nor the shutdown function runs, and the steps it had open
     * read `running` for ever. Returns how many were closed.
     *
     * In the worker being stopped — the time limit fails the job in that process, before it is killed — exactly the
     * runs this process opened. Elsewhere (a run found abandoned after a restart), the process that opened them is
     * gone and nothing names them: every run still open since the task began. The tasks run one at a time on the
     * long-task worker, so those were its; an import started by hand from a shell meanwhile would be closed too,
     * and puts its own answer back when it ends.
     */
    public static function closeAbandoned(CarbonInterface $since, string $message = self::STOPPED): int
    {
        $own = array_keys(self::$open);
        self::$open = [];

        $query = SourceRun::query()->where('status', RunStatus::Running);
        $own === [] ? $query->where('started_at', '>=', $since) : $query->whereKey($own);

        return $query->update(['status' => RunStatus::Failed, 'message' => $message, 'finished_at' => Carbon::now()]);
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
            ->orderByDesc('id')
            ->first();
    }

    public function lastSuccessForResource(SourceName $source, string $resourceId): ?SourceRun
    {
        return SourceRun::query()
            ->where('source', $source->value)
            ->where('status', RunStatus::Success)
            ->where('resource_id', $resourceId)
            ->orderByDesc('started_at')
            ->orderByDesc('id')
            ->first();
    }
}
