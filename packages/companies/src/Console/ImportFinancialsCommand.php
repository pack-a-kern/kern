<?php

declare(strict_types=1);

namespace Kern\Companies\Console;

use Illuminate\Console\Command;
use Kern\Companies\Sources\Mfinante\ImportFinancials;

/**
 * Load the latest year of company accounts (bilanț) from the Ministry of Finance open data. Run on demand
 * or let the watcher run it; it skips itself when the published file has not changed.
 */
final class ImportFinancialsCommand extends Command
{
    use PrintsRefusals;

    protected $signature = 'companies:import-financials
        {--year= : One past year to backfill; omit for the latest}
        {--from= : Every year from this one to the latest, oldest first}';

    protected $description = 'Load a year of company accounts (bilanț) from the Ministry of Finance.';

    public function handle(ImportFinancials $import): int
    {
        $year = $this->option('year');
        $from = $this->option('from');

        foreach (['year' => $year, 'from' => $from] as $option => $value) {
            if ($value !== null && ! ctype_digit((string) $value)) {
                $this->error("--{$option} must be a four-digit year.");

                return self::INVALID;
            }
        }

        if ($year !== null && $from !== null) {
            $this->error('Give --year or --from, not both.');

            return self::INVALID;
        }

        return $this->printingRefusals(function () use ($import, $year, $from): int {
            $runs = $from !== null ? $import->importSince((int) $from) : $import->import($year === null ? null : (int) $year);

            foreach ($runs as $run) {
                $this->info("Financials {$run->resource_name}: {$run->status->value} — {$run->rows_written} companies.");
            }

            return self::SUCCESS;
        });
    }
}
