<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Elicitatie;

/**
 * A record e-licitatie knew, read and written: its id there, and whether its state there no longer changes — then
 * it is not read again.
 */
final readonly class LiveRead
{
    public function __construct(
        public int $externalId,
        public bool $final,
    ) {
    }
}
