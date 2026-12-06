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
 * fit in half of PHP's memory limit, leaving the rest to the run; past that, or with no limit to measure
 * against, the temp files remain the safe fallback.
 */
final readonly class SharedStringsCache implements CachingStrategyFactoryInterface
{
    /** Measured on the SEAP direct-acquisitions report, with headroom: 80 MB over 798 104 strings. */
    private const BYTES_PER_STRING = 128;

    /** OpenSpout's temp-file cache writes its strings this many to a file. */
    private const STRINGS_PER_TEMP_FILE = 10_000;

    public function createBestCachingStrategy(?int $sharedStringsUniqueCount, string $tempFolder): CachingStrategyInterface
    {
        $limitKb = (new MemoryLimit((string) ini_get('memory_limit')))->getMemoryLimitInKB();
        $fits = $sharedStringsUniqueCount !== null
            && $limitKb > 0
            && $sharedStringsUniqueCount * self::BYTES_PER_STRING <= $limitKb * 1024 / 2;

        return $fits ? new InMemoryStrategy() : new FileBasedStrategy($tempFolder, self::STRINGS_PER_TEMP_FILE);
    }
}
