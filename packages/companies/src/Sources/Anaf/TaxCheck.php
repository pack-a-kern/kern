<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Anaf;

/** What one request to ANAF recorded: how many of the CUIs asked about it found, and how many it does not know. */
final readonly class TaxCheck
{
    public function __construct(
        public int $found,
        public int $notFound,
    ) {
    }
}
