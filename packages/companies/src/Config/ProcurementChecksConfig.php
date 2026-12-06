<?php

declare(strict_types=1);

namespace Kern\Companies\Config;

/**
 * How a direct acquisition's value is checked after a SEAP import ({@see \Kern\Companies\Sources\Seap\DirectAcquisitionValues}):
 * the value in lei above which it is looked at, and how many days after it a correcting notice may follow.
 * Values from the environment, validated once by {@see CompaniesConfig}.
 */
final readonly class ProcurementChecksConfig
{
    public function __construct(
        public int $suspectAboveLei,
        public int $correctionDays,
    ) {
    }
}
