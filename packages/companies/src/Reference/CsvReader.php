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
 * misaligned.
 */
final class CsvReader
{
    /**
     * @return Generator<int, array<string, string>>
     */
    public static function rows(string $path, string $delimiter): Generator
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException("Cannot read file: {$path}");
        }

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw new InvalidArgumentException("Cannot open file: {$path}");
        }

        try {
            // escape is passed empty: the open-data files do not use backslash escaping, and PHP 8.4
            // deprecates relying on the default. enclosure stays the standard double quote.
            $header = fgetcsv($handle, null, $delimiter, '"', '');

            if (! is_array($header) || $header === [null]) {
                throw new InvalidArgumentException("The file is empty: {$path}");
            }

            $header = array_map(static fn ($name): string => strtolower(trim((string) $name)), $header);
            // Strip a UTF-8 BOM from the first header name, so a file saved with one still keys correctly.
            $header[0] = (string) preg_replace('/^\x{FEFF}/u', '', $header[0]);

            $line = 1;
            while (($row = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
                $line++;

                if ($row === [null]) {
                    continue; // a blank line
                }

                if (count($row) !== count($header)) {
                    throw new InvalidArgumentException(
                        "{$path} line {$line}: expected " . count($header) . ' columns, got ' . count($row) . '.',
                    );
                }

                yield array_combine($header, array_map(static fn ($value): string => trim((string) $value), $row));
            }
        } finally {
            fclose($handle);
        }
    }
}
