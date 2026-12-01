<?php

declare(strict_types=1);

namespace Kern\Companies\Scheduling;

use Kern\Companies\Enums\SourceName;
use Kern\Companies\Sources\Onrc\ImportCaenCodes;

/**
 * The scheduled slice of the CAEN nomenclature: refresh the activity codes (both revisions) from the ONRC
 * dataset's N_CAEN file. Cheap, and skips itself when the published file has not changed.
 */
final readonly class CaenScheduledRunner implements ScheduledRunner
{
    public function __construct(private ImportCaenCodes $import)
    {
    }

    public function source(): SourceName
    {
        return SourceName::Caen;
    }

    public function runIncremental(): int
    {
        return $this->import->import()->rows_written;
    }
}
