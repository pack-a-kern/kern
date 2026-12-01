<?php

declare(strict_types=1);

namespace Kern\Companies\Reference;

use DateTimeInterface;
use Generator;
use InvalidArgumentException;
use OpenSpout\Reader\ODS\Reader as OdsReader;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

/**
 * Read an XLSX or ODS workbook a row at a time through OpenSpout, which parses the sheet XML as a stream, so
 * a large spreadsheet is never inflated whole into memory the way a load-everything reader would. Only the
 * first sheet is read; its first non-empty row is the header, lower-cased and trimmed to become each row's
 * keys, matching {@see CsvReader}. A short trailing row is padded to the header width rather than failing,
 * since spreadsheets routinely omit empty trailing cells.
 */
final class SpreadsheetReader
{
    /**
     * @return Generator<int, array<string, string>>
     */
    public static function rows(string $path, string $format): Generator
    {
        $reader = match (strtolower($format)) {
            'xlsx' => new XlsxReader(),
            'ods' => new OdsReader(),
            default => throw new InvalidArgumentException("SpreadsheetReader cannot read a '{$format}' file."),
        };

        $reader->open($path);

        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $header = null;

                foreach ($sheet->getRowIterator() as $row) {
                    $cells = array_map(self::cell(...), $row->toArray());

                    if ($header === null) {
                        $header = array_map(static fn (string $name): string => strtolower(trim($name)), $cells);
                        $header[0] = (string) preg_replace('/^\x{FEFF}/u', '', $header[0] ?? '');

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
        }
    }

    private static function cell(mixed $value): string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        return trim((string) ($value ?? ''));
    }
}
