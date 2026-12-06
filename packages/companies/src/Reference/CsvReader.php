<?php

declare(strict_types=1);

namespace Kern\Companies\Reference;

use Generator;
use InvalidArgumentException;

/**
 * Read a reference CSV a row at a time, so a nomenclature of millions of rows (the ONRC company dump is
 * hundreds of megabytes) never sits whole in memory. The delimiter is the source's own — the open-data
 * files variously use `,`, `;` or `^`, so the caller passes it rather than the reader assuming one. The
 * first line is the header; its names are lower-cased and trimmed and become each row's keys. A data row
 * whose column count does not match the header fails loudly, naming the line, rather than being silently
 * misaligned — save one ending in a delimiter the header does not (the Ministry's taxpayer register ends every
 * row in `^`): that last, empty column is no column.
 *
 * A file that does not quote its values is read unquoted: the Ministry's register writes a quote as part of a
 * name (`" ANA GOLUMBEANU - BIROU…`, never closed), which a CSV parser takes for an open quote and reads on
 * through the following lines. Such a file has no way to hold a line break in a value either, yet does — a
 * street name broken over two lines — so a line short of the header's columns is joined with the next until
 * it has them all; one that overshoots fails.
 */
final class CsvReader
{
    /**
     * @param  bool  $quoted  whether values may be enclosed in double quotes (the CSV convention); false reads each
     *     line split on the delimiter alone
     * @return Generator<int, array<string, string>>
     */
    public static function rows(string $path, string $delimiter, bool $quoted = true): Generator
    {
        if ($delimiter === '') {
            throw new InvalidArgumentException('A delimited file needs a delimiter.');
        }

        if (! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException("Cannot read file: {$path}");
        }

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw new InvalidArgumentException("Cannot open file: {$path}");
        }

        try {
            $header = $quoted ? fgetcsv($handle, null, $delimiter, '"', '') : self::plainLine($handle, $delimiter);

            if (! is_array($header) || $header === [null]) {
                throw new InvalidArgumentException("The file is empty: {$path}");
            }

            $header = array_map(static fn ($name): string => strtolower(trim((string) $name)), $header);
            // Strip a UTF-8 BOM from the first header name, so a file saved with one still keys correctly.
            $header[0] = (string) preg_replace('/^\x{FEFF}/u', '', $header[0]);
            $records = $quoted ? self::quotedRecords($handle, $delimiter) : self::plainRecords($handle, $delimiter, count($header));

            foreach ($records as $line => $row) {
                if (count($row) === count($header) + 1 && end($row) === '') {
                    array_pop($row);
                }

                if (count($row) !== count($header)) {
                    throw new InvalidArgumentException(
                        "{$path} line {$line}: expected " . count($header) . ' columns, got ' . count($row) . '.',
                    );
                }

                yield array_combine($header, array_map(trim(...), $row));
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * The data records, CSV-quoted, each keyed by its line in the file; blank lines skipped.
     *
     * @param  resource  $handle
     * @return Generator<int, list<string>>
     */
    private static function quotedRecords($handle, string $delimiter): Generator
    {
        $line = 1;

        // escape is passed empty: the open-data files do not use backslash escaping, and PHP 8.4 deprecates
        // relying on the default. enclosure stays the standard double quote.
        while (($record = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
            $line++;

            if ($record !== [null]) {
                yield $line => array_map(static fn ($value): string => (string) $value, $record);
            }
        }
    }

    /**
     * The data records, each a line split on the delimiter and keyed by that line; blank lines skipped. A
     * record short of $columns takes in the following lines, the value broken across them rejoined with a space.
     *
     * @param  resource  $handle
     * @param  non-empty-string  $delimiter
     * @return Generator<int, list<string>>
     */
    private static function plainRecords($handle, string $delimiter, int $columns): Generator
    {
        $line = 1;
        $pending = null;

        while (($fields = self::plainLine($handle, $delimiter, $line)) !== null) {
            if ($pending === null) {
                $pending = [$line, $fields];
            } else {
                $pending[1][count($pending[1]) - 1] .= ' ' . array_shift($fields);
                $pending[1] = [...$pending[1], ...$fields];
            }

            if (count($pending[1]) >= $columns) {
                yield $pending[0] => $pending[1];
                $pending = null;
            }
        }

        if ($pending !== null) {
            yield $pending[0] => $pending[1];   // a last record still short: the caller refuses it, by its line
        }
    }

    /**
     * The next non-blank line split on the delimiter, or null at the end; $line counts the lines read.
     *
     * @param  resource  $handle
     * @param  non-empty-string  $delimiter
     * @return list<string>|null
     */
    private static function plainLine($handle, string $delimiter, int &$line = 0): ?array
    {
        while (($text = fgets($handle)) !== false) {
            $line++;
            $text = rtrim($text, "\r\n");

            if ($text !== '') {
                return explode($delimiter, $text);
            }
        }

        return null;
    }
}
