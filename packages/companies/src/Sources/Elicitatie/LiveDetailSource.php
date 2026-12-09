<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Elicitatie;

/**
 * How one kind of record is read from e-licitatie: its number searched for in the kind's list, for e-licitatie's id,
 * then its view by that id, and what is kept of the two written over what an earlier read kept.
 */
interface LiveDetailSource
{
    public function kind(): LiveKind;

    /**
     * Read and write the record; null when e-licitatie does not know the number.
     *
     * @throws ElicitatieUnavailable|ElicitatieRefused|ElicitatieBusy
     */
    public function read(string $number, int $waitSeconds): ?LiveRead;
}
