<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Wallet\DataTransferObjects;

/**
 * A purchase corrected: what a person entered, and only that — the instrument and where it is held are the
 * purchase's identity, entered again rather than edited. A null field is left as it is.
 */
final readonly class EditHoldingInput
{
    /**
     * @param  numeric-string|null  $units
     * @param  numeric-string|null  $pricePerUnit
     */
    public function __construct(
        public string $lotId,
        public ?string $units,
        public ?string $pricePerUnit,
        public ?string $boughtOn,
        public ?int $feesMinor,
        public ?string $actorId,
    ) {
    }
}
