<?php

declare(strict_types=1);

namespace Kern\Companies\Reference;

use DateInterval;
use DateTimeInterface;
use Generator;
use InvalidArgumentException;
use Kern\Companies\Support\Value;
use OpenSpout\Reader\ODS\Reader as OdsReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

/**
 * Read an XLSX or ODS workbook a row at a time through OpenSpout, which parses the sheet XML as a stream, so
 * a large spreadsheet is never inflated whole into memory the way a load-everything reader would. Only the
 * first sheet is read; its first row naming at least two columns is the header — a title or a blank line above
 * it is passed over — lower-cased and trimmed to become each row's
 * keys, matching {@see CsvReader} — a column with no name of its own named after the one before it ({@see header()}). A short trailing row is padded to the header width rather than failing,
 * since spreadsheets routinely omit empty trailing cells. An XLSX file's shared strings are held where
 * {@see SharedStringsCache} says they fit, and a memory limit it raised for them is put back once the file is closed.
 */
final class SpreadsheetReader
{
    /**
     * @return Generator<int, array<string, string>>
     */
    public static function rows(string $path, string $format): Generator
    {
        $strings = new SharedStringsCache();
        $reader = match (strtolower($format)) {
            'xlsx' => new XlsxReader(cachingStrategyFactory: $strings),
            'ods' => new OdsReader(),
            default => throw new InvalidArgumentException("SpreadsheetReader cannot read a '{$format}' file."),
        };

        try {
            // Inside: opening reads the shared strings, where the limit may be raised, and a file that breaks
            // there must still give it back.
            $reader->open($path);

            foreach ($reader->getSheetIterator() as $sheet) {
                $header = null;

                foreach ($sheet->getRowIterator() as $row) {
                    $cells = array_map(self::cell(...), $row->toArray());

                    if ($header === null) {
                        // A title above the header — SEAP's 2023 contract changes open with "Raport Date din
                        // modificare contract Trimestru" — is one cell; a header names at least two columns.
                        if (count(array_filter($cells, static fn (string $cell): bool => trim($cell) !== '')) >= 2) {
                            $header = self::header(array_values($cells));
                        }

                        continue;
                    }

                    if (implode('', $cells) === '') {
                        continue; // a blank row
                    }

                    $width = count($header);
                    $cells = array_pad(array_slice($cells, 0, $width), $width, '');

                    yield array_combine($header, $cells);
                }

                break; // the first sheet carries the data; the rest, where present, are notes
            }
        } finally {
            $reader->close();
            $strings->restore();
        }
    }

    /**
     * The header's names, lower-cased and trimmed. A column with no name of its own, after one that has, is named
     * after it — `… (2)`, `… (3)` — where a merged title spans several columns and the names that tell them apart
     * sit in rows below: SEAP's older contract changes put value, currency, value and currency under one
     * "VII.2.3 Creșterea prețului". Left blank, they would all be one key and the last would hide the others.
     *
     * @param  list<string>  $cells
     * @return list<string>
     */
    private static function header(array $cells): array
    {
        $header = [];
        $named = '';
        $position = 1;

        foreach ($cells as $index => $cell) {
            $name = strtolower(trim($cell));

            if ($index === 0) {
                $name = (string) preg_replace('/^\x{FEFF}/u', '', $name);
            }

            if ($name !== '') {
                [$named, $position] = [$name, 1];
            } elseif ($named !== '') {
                $name = $named . ' (' . (string) ++$position . ')';
            }

            $header[] = $name;
        }

        return $header;
    }

    private static function cell(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        // A cell formatted as a time or a duration comes back as an interval: written as hours, minutes and
        // seconds, the hours running past 24 for a long one.
        if ($value instanceof DateInterval) {
            return sprintf('%02d:%02d:%02d', (($value->days === false ? $value->d : $value->days) * 24) + $value->h, $value->i, $value->s);
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return Value::text($value);
    }
}
