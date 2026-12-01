<?php

declare(strict_types=1);

namespace Kern\Companies\Scheduling;

use Kern\Companies\Enums\SourceName;
use Kern\Companies\Sources\ELicitatie\ImportProcurementReports;

/**
 * The scheduled slice of the SEAP open-data procurement history: refresh the latest year's quarterly
 * reports. A quarter changes only when ADR republishes it, so the daily check mostly finds each file
 * unchanged and does nothing.
 */
final readonly class ProcurementReportsScheduledRunner implements ScheduledRunner
{
    public function __construct(private ImportProcurementReports $import)
    {
    }

    public function source(): SourceName
    {
        return SourceName::SeapOpenData;
    }

    public function runIncremental(): int
    {
        return $this->import->import();
    }
}
