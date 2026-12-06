<?php

declare(strict_types=1);

namespace Kern\Companies\Queries;

use Kern\Companies\Models\SeapContract;
use Kern\Companies\Models\SeapContractChange;
use Kern\Companies\Models\SeapDirectAcquisition;

/**
 * One procurement record in full: the record as lists show it, the row it was read from (a contract with its
 * procedure and lots, or a direct acquisition), SEAP's classification of it by term kind (`procedure_type`,
 * `contract_type`, `award_criteria`, …, each its label), and — for a contract — the amendments published to it.
 */
final readonly class ProcurementRecordDetail
{
    /**
     * @param  array<string, string>  $terms
     * @param  list<SeapContractChange>  $changes
     */
    public function __construct(
        public ProcurementRecord $record,
        public SeapContract|SeapDirectAcquisition $row,
        public array $terms,
        public array $changes,
    ) {
    }
}
