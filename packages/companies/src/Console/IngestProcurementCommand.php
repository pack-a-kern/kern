<?php

declare(strict_types=1);

namespace Kern\Companies\Console;

use Illuminate\Console\Command;
use Illuminate\Support\CarbonImmutable;
use Kern\Companies\Sources\ELicitatie\ImportDirectAcquisitions;
use Throwable;

/**
 * Ingest a day, or a range of days, of SEAP/e-licitatie direct acquisitions. The watcher calls the same
 * import for the recent day on its schedule; this is the hand on it, for a backfill or a re-read.
 *
 * No day defaults: the range is given explicitly, so a mistaken empty run cannot quietly read "today".
 */
final class IngestProcurementCommand extends Command
{
    protected $signature = 'companies:ingest-procurement
        {--from= : the first day to read, YYYY-MM-DD}
        {--to= : the last day to read, YYYY-MM-DD; defaults to --from}
        {--historic : read from the pre-2019 archive host}';

    protected $description = 'Read a day or range of SEAP/e-licitatie direct acquisitions into the companies record.';

    public function handle(ImportDirectAcquisitions $import): int
    {
        $from = $this->date($this->option('from'));

        if ($from === null) {
            $this->error('--from is required and must be a date (YYYY-MM-DD).');

            return self::FAILURE;
        }

        $to = $this->option('to') === null ? $from : $this->date($this->option('to'));

        if ($to === null || $to->lessThan($from)) {
            $this->error('--to must be a date (YYYY-MM-DD) on or after --from.');

            return self::FAILURE;
        }

        $historic = (bool) $this->option('historic');
        $total = 0;

        for ($day = $from; $day->lessThanOrEqualTo($to); $day = $day->addDay()) {
            $date = $day->format('Y-m-d');

            try {
                $count = $import->importDay($date, $historic);
            } catch (Throwable $exception) {
                $this->error("{$date}: {$exception->getMessage()}");

                return self::FAILURE;
            }

            $this->line("{$date}: {$count}");
            $total += $count;
        }

        $this->info("Done. {$total} record(s) ingested.");

        return self::SUCCESS;
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        $date = CarbonImmutable::createFromFormat('!Y-m-d', $value);

        return $date !== false && $date->format('Y-m-d') === $value ? $date : null;
    }
}
