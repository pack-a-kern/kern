<?php

declare(strict_types=1);

namespace Kern\TaxRomania\StatementImport\DataTransferObjects;

/**
 * One payee name as the cleaner returned it: the canonical name and what kind of party it is
 * (merchant, company, person, other, or empty for an empty input).
 */
final readonly class CleanedPayee
{
    public function __construct(
        public string $clean,
        public string $type,
    ) {
    }
}
