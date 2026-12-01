<?php

declare(strict_types=1);

namespace Kern\Companies\Queries;

use Illuminate\Database\Eloquent\Collection;
use Kern\Companies\Models\CompanyProcurement;

/**
 * The procurement a CPV code covers: the code, the count and total value across every record, and the most
 * recent records themselves (ADR 0032).
 */
final readonly class ProcurementByCpvData
{
    /**
     * @param  Collection<int, CompanyProcurement>  $records
     */
    public function __construct(
        public string $cpvCode,
        public int $contractsCount,
        public int $totalValueBani,
        public Collection $records,
    ) {
    }
}
