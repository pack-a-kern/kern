<?php

declare(strict_types=1);

namespace Kern\Companies\Queries;

/**
 * How much procurement a filter names: the records and their value (in bani), by year and by month (`period`
 * is `YYYY` or `YYYY-MM`), and how many distinct authorities bought and suppliers won.
 */
final readonly class ProcurementSummary
{
    /**
     * @param  list<array{period: string, count: int, value_bani: int}>  $years
     * @param  list<array{period: string, count: int, value_bani: int}>  $months
     */
    public function __construct(
        public int $total,
        public int $valueBani,
        public int $authorities,
        public int $suppliers,
        public array $years,
        public array $months,
    ) {
    }
}
