<?php

declare(strict_types=1);

namespace Kern\Companies\Reference;

use Generator;
use InvalidArgumentException;

/**
 * Stream a bulk open-data file a row at a time, choosing the reader by the resource's format: a delimited
 * text file — CSV, or a TXT that is really delimited text, as the Ministry of Finance publishes — through
 * {@see CsvReader} with the source's own delimiter, and XLSX or ODS through {@see SpreadsheetReader}. Every
 * path is constant-memory, so a file of any size is safe to read inside a queued job.
 *
 * The legacy binary `.xls` is refused on purpose: OpenSpout cannot stream it, and loading it whole would be
 * the very thing this layer exists to avoid. A source whose publisher offers only `.xls` must either prefer
 * another format or be handled deliberately — never by silently inflating a large workbook into memory.
 */
final class TabularReader
{
    /**
     * @param  bool  $quoted  whether a delimited file quotes its values; see {@see CsvReader::rows()}
     * @return Generator<int, array<string, string>>
     */
    public static function rows(string $path, string $format, string $delimiter, bool $quoted = true): Generator
    {
        return match (strtolower(trim($format))) {
            'csv', 'txt' => CsvReader::rows($path, $delimiter, $quoted),
            'xlsx', 'ods' => SpreadsheetReader::rows($path, $format),
            default => throw new InvalidArgumentException(
                "Cannot stream a '{$format}' file; prefer a CSV, XLSX or ODS resource for this source.",
            ),
        };
    }
}
