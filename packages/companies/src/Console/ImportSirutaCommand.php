<?php

declare(strict_types=1);

namespace Kern\Companies\Console;

use Illuminate\Console\Command;
use Kern\Companies\Sources\Siruta\ImportSiruta;

/**
 * Load the SIRUTA territorial nomenclature from its data.gov.ro file. Run on demand or let the watcher run
 * it; it skips itself when the published file has not changed.
 */
final class ImportSirutaCommand extends Command
{
    protected $signature = 'companies:import-siruta';

    protected $description = 'Load the SIRUTA territorial nomenclature from its data.gov.ro file.';

    public function handle(ImportSiruta $import): int
    {
        $run = $import->import();

        $this->info("SIRUTA: {$run->status->value} — {$run->rows_written} places (resource {$run->resource_id}).");

        return self::SUCCESS;
    }
}
