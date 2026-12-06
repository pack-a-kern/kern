<?php

declare(strict_types=1);

namespace Kern\Companies\Scheduling;

use Kern\Companies\Enums\SourceName;
use Kern\Companies\Sources\Siruta\ImportSiruta;

/**
 * The scheduled slice of SIRUTA: refresh the territorial nomenclature from its data.gov.ro file. Skips
 * itself when the published file has not changed.
 */
final readonly class SirutaScheduledRunner implements ScheduledRunner
{
    public function __construct(private ImportSiruta $import)
    {
    }

    public function source(): SourceName
    {
        return SourceName::Siruta;
    }

    public function runIncremental(): int
    {
        return $this->import->import()['siruta']->rows_written;
    }
}
