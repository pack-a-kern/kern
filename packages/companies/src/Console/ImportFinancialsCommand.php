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
    protected $signature = 'companies:import-financials';

    protected $description = 'Load the latest year of company accounts (bilanț) from the Ministry of Finance.';

    public function handle(ImportFinancials $import): int
    {
        $run = $import->import();

        $this->info("Financials: {$run->status->value} — {$run->rows_written} companies (resource {$run->resource_id}).");

        return self::SUCCESS;
    }
}
