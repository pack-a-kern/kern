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
    protected $signature = 'companies:import-financials {--year= : A past year to backfill; omit for the latest}';

    protected $description = 'Load a year of company accounts (bilanț) from the Ministry of Finance.';

    public function handle(ImportFinancials $import): int
    {
        $year = $this->option('year');

        if ($year !== null && ! ctype_digit((string) $year)) {
            $this->error('--year must be a four-digit year.');

            return self::INVALID;
        }

        $run = $import->import($year === null ? null : (int) $year);

        $this->info("Financials: {$run->status->value} — {$run->rows_written} companies (resource {$run->resource_id}).");

        return self::SUCCESS;
    }
}
