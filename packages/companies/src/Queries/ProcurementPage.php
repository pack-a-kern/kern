<?php

declare(strict_types=1);

namespace Kern\Companies\Queries;

/** A page of procurement records, newest first, and how many the filter names in all. */
final readonly class ProcurementPage
{
    /**
     * @param  list<ProcurementRecord>  $records
     */
    public function __construct(
        public int $total,
        public array $records,
    ) {
    }
}
