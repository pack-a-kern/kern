<?php

declare(strict_types=1);

namespace Kern\Companies\Queries;

/**
 * Which procurement records a question is about — any combination, every part optional:
 *
 *  - `supplier` / `authority`: a party by CUI (a supplier is any winner of a contract, or a direct
 *    acquisition's supplier);
 *  - `county` / `locality`: SIRUTA codes of where a party is, on the `side` asked: the authority's, the
 *    supplier's, or either;
 *  - `cpv`, `kind` (contract or direct acquisition), `text` (in the title), the day range and value range
 *    (in bani) of the record.
 */
final readonly class ProcurementFilter
{
    public const SIDE_AUTHORITY = 'authority';

    public const SIDE_SUPPLIER = 'supplier';

    public const SIDE_EITHER = 'either';

    public function __construct(
        public ?string $supplier = null,
        public ?string $authority = null,
        public ?string $cpv = null,
        public ?int $county = null,
        public ?int $locality = null,
        public string $side = self::SIDE_EITHER,
        public ?string $kind = null,
        public ?string $text = null,
        public ?string $from = null,
        public ?string $to = null,
        public ?int $minBani = null,
        public ?int $maxBani = null,
    ) {
    }

    public function placed(): bool
    {
        return $this->county !== null || $this->locality !== null;
    }
}
