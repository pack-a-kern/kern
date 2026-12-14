<?php

declare(strict_types=1);

namespace Kern\Companies\Reference;

use OpenSpout\Reader\XLSX\Manager\SharedStringsCaching\CachingStrategyFactoryInterface;
use OpenSpout\Reader\XLSX\Manager\SharedStringsCaching\CachingStrategyInterface;
use OpenSpout\Reader\XLSX\Manager\SharedStringsCaching\FileBasedStrategy;
use OpenSpout\Reader\XLSX\Manager\SharedStringsCaching\InMemoryStrategy;
use OpenSpout\Reader\XLSX\Manager\SharedStringsCaching\MemoryLimit;

/**
 * Where an XLSX workbook's shared strings (each distinct text cell, stored once) are kept while its rows are
 * read. OpenSpout's own choice budgets 12 KB a string, so any real export — SEAP's direct acquisitions hold
 * 798 104 distinct strings, ~9.5 GB by that budget — falls to its temp-file cache, which reloads a file of
 * strings for nearly every cell: 636 rows/s on that report. Held in memory they cost what was measured there,
 * ~100 bytes each (80 MB), and the same report reads at 4 483 rows/s. The strings stay in memory when they
 * fit in half of PHP's memory limit, leaving the rest to the run.
 *
 * A workbook whose strings need more than the limit gives is read with the limit raised for it — never past
 * {@see CEILING} — and {@see restore()} puts it back once the file is closed: SEAP's direct acquisitions for
 * the second quarter of 2025 hold 1 086 266 strings, just past the 256 MB worker's half, and read from the
 * temp files took 35 minutes where the quarter before took 3. Past the ceiling, or with no limit to measure
 * against, the temp files remain the safe fallback.
 */
final class SharedStringsCache implements CachingStrategyFactoryInterface
{
    /** Measured on the SEAP direct-acquisitions report, with headroom: 80 MB over 798 104 strings. */
    private const BYTES_PER_STRING = 128;

    /** OpenSpout's temp-file cache writes its strings this many to a file. */
    private const STRINGS_PER_TEMP_FILE = 10_000;

    /** The most a worker's limit is raised to for one workbook: the queue container holds 2 GB for all of them. */
    private const CEILING = 512 * 1024 * 1024;

    /** The limit to put back, once one was raised. */
    private ?string $raisedFrom = null;

    public function createBestCachingStrategy(?int $sharedStringsUniqueCount, string $tempFolder): CachingStrategyInterface
    {
        $limit = (string) ini_get('memory_limit');
        $limitBytes = (new MemoryLimit($limit))->getMemoryLimitInKB() * 1024;

        if ($sharedStringsUniqueCount === null || $limitBytes <= 0) {
            return $this->onDisk($tempFolder);
        }

        // The strings in at most half of the limit, the other half left to the run.
        $needed = $sharedStringsUniqueCount * self::BYTES_PER_STRING * 2;

        if ($needed <= $limitBytes) {
            return new InMemoryStrategy();
        }

        if ($needed <= self::CEILING && ini_set('memory_limit', (string) $needed) !== false) {
            $this->raisedFrom ??= $limit;

            return new InMemoryStrategy();
        }

        return $this->onDisk($tempFolder);
    }

    /** The limit as it was before this workbook, once it is closed and its strings let go. */
    public function restore(): void
    {
        if ($this->raisedFrom !== null) {
            ini_set('memory_limit', $this->raisedFrom);
            $this->raisedFrom = null;
        }
    }

    private function onDisk(string $tempFolder): FileBasedStrategy
    {
        return new FileBasedStrategy($tempFolder, self::STRINGS_PER_TEMP_FILE);
    }
}
