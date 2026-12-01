<?php

declare(strict_types=1);

namespace Kern\Companies\Reference;

use Generator;
use InvalidArgumentException;

/**
 * Stream a bulk open-data file a row at a time, choosing the reader by the resource's format: CSV (with the
 * source's own delimiter) through {@see CsvReader}, XLSX or ODS through {@see SpreadsheetReader}. Every path
 * is constant-memory, so a file of any size is safe to read inside a queued job.
 *
 * The legacy binary `.xls` is refused on purpose: OpenSpout cannot stream it, and loading it whole would be
 * the very thing this layer exists to avoid. A source whose publisher offers only `.xls` must either prefer
 * another format or be handled deliberately — never by silently inflating a large workbook into memory.
 */
final class TabularReader
{
    /**
     * @return Generator<int, array<string, string>>
     */
    public static function rows(string $path, string $format, string $delimiter): Generator
    {
        return match (strtolower(trim($format))) {
            'csv' => CsvReader::rows($path, $delimiter),
            'xlsx', 'ods' => SpreadsheetReader::rows($path, $format),
            default => throw new InvalidArgumentException(
                "Cannot stream a '{$format}' file; prefer a CSV, XLSX or ODS resource for this source.",
            ),
        };
    }
}
