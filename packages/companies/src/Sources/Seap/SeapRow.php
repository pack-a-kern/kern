<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Seap;

use DateTimeImmutable;
use Kern\Companies\Support\Money;

/**
 * One row of a SEAP report, its cells keyed by the lower-cased header, read as the types the record keeps.
 * Each reader takes the column's name — or several, where ADR has spelled one column differently from one
 * quarter to another (`contractul este impartit in loturi?` / `… pe loturi?`) — and the first one the row
 * carries with a value answers. An empty cell is null, never an empty string or a zero.
 */
final readonly class SeapRow
{
    /**
     * @param  array<string, string>  $cells
     */
    public function __construct(private array $cells)
    {
    }

    public function has(string $column): bool
    {
        return array_key_exists($column, $this->cells);
    }

    /** The trimmed text, cut to `$max` characters (a column's width), or null where the row has none. */
    public function text(int $max, string ...$columns): ?string
    {
        foreach ($columns as $column) {
            $value = trim($this->cells[$column] ?? '');

            if ($value !== '') {
                return mb_substr($value, 0, $max);
            }
        }

        return null;
    }

    /**
     * A date as `Y-m-d`. The reader hands a dated cell back in that form; a cell ADR left as an Excel serial
     * number (days since 1899-12-30) is converted.
     */
    public function date(string ...$columns): ?string
    {
        $value = $this->text(32, ...$columns);

        if ($value === null) {
            return null;
        }

        if (is_numeric($value)) {
            $days = (int) floor((float) $value);

            return $days > 0 ? (new DateTimeImmutable('1899-12-30'))->modify("+{$days} days")->format('Y-m-d') : null;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', substr($value, 0, 10));

        return $date === false ? null : $date->format('Y-m-d');
    }

    /** An amount in lei, as bani; a decimal comma and thousands spaces are read as ADR writes them. */
    public function bani(string ...$columns): ?int
    {
        $value = str_replace([' ', ','], ['', '.'], $this->text(64, ...$columns) ?? '');

        return is_numeric($value) ? Money::baniFromLei($value) : null;
    }

    /** A yes/no column (`Da` / `Nu`); anything else is not known. */
    public function flag(string ...$columns): ?bool
    {
        return match (mb_strtolower($this->text(8, ...$columns) ?? '')) {
            'da' => true,
            'nu' => false,
            default => null,
        };
    }
}
