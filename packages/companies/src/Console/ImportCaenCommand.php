<?php

declare(strict_types=1);

namespace Kern\Companies\Console;

use Illuminate\Console\Command;
use Kern\Companies\Sources\Onrc\ImportCaenCodes;

/**
 * Load the CAEN activity nomenclature — both revisions — from the ONRC open dataset's N_CAEN file. Run on
 * demand or let the watcher run it; it is cheap and skips itself when the published file has not changed.
 */
final class ImportCaenCommand extends Command
{
    protected $signature = 'companies:import-caen';

    protected $description = 'Load the CAEN activity nomenclature (both revisions) from the ONRC open dataset.';

    public function handle(ImportCaenCodes $import): int
    {
        $run = $import->import();

        $this->info("CAEN: {$run->status->value} — {$run->rows_written} codes (resource {$run->resource_id}).");

        return self::SUCCESS;
    }
}
