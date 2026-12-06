<?php

declare(strict_types=1);

namespace Kern\Companies\Scheduling;

use Kern\Companies\Enums\SourceName;
use Kern\Companies\Sources\Mfinante\ImportFinancials;

/**
 * The scheduled slice of the Ministry of Finance: refresh the latest year of company accounts, each kind
 * of filer its own file. The files change once a year, so the daily check almost always finds them
 * unchanged and does nothing.
 */
final readonly class MfinanteScheduledRunner implements ScheduledRunner
{
    public function __construct(private ImportFinancials $import)
    {
    }

    public function source(): SourceName
    {
        return SourceName::MinisterulFinantelor;
    }

    public function runIncremental(): int
    {
        return array_sum(array_map(static fn ($run): int => $run->rows_written, $this->import->import()));
    }
}
