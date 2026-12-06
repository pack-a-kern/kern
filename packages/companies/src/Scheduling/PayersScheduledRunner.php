<?php

declare(strict_types=1);

namespace Kern\Companies\Scheduling;

use Kern\Companies\Enums\SourceName;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Sources\Mfinante\ImportPayers;

/**
 * The scheduled slice of the Ministry of Finance's taxpayer register: refresh the latest edition. It is
 * published once a year and updated once or twice, so the daily check almost always finds it unchanged.
 */
final readonly class PayersScheduledRunner implements ScheduledRunner
{
    public function __construct(private ImportPayers $import)
    {
    }

    public function source(): SourceName
    {
        return SourceName::MfPayers;
    }

    public function runIncremental(): int
    {
        return array_sum(array_map(static fn (SourceRun $run): int => $run->rows_written, $this->import->import()));
    }
}
