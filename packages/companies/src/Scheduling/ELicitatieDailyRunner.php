<?php

declare(strict_types=1);

namespace Kern\Companies\Scheduling;

use Illuminate\Support\Carbon;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Sources\ELicitatie\ImportDirectAcquisitions;

/**
 * The scheduled slice of SEAP/e-licitatie: the day just past, finalised acquisitions. Run daily, it keeps
 * the procurement table current; a gap of several days is backfilled by hand with companies:ingest-procurement.
 */
final readonly class ELicitatieDailyRunner implements ScheduledRunner
{
    public function __construct(private ImportDirectAcquisitions $import)
    {
    }

    public function source(): SourceName
    {
        return SourceName::ELicitatie;
    }

    public function runIncremental(): int
    {
        return $this->import->importDay(Carbon::yesterday()->format('Y-m-d'));
    }
}
