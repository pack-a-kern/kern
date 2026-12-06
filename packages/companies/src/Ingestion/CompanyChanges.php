<?php

declare(strict_types=1);

namespace Kern\Companies\Ingestion;

/** What merging a register file into the companies changed, beside how many companies the file listed. */
final readonly class CompanyChanges
{
    public function __construct(
        public int $inFile,
        public int $added,
        public int $changed,
        public int $missing,
        public int $returned,
    ) {
    }
}
