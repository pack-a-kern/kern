<?php

declare(strict_types=1);

namespace Kern\Companies\Console;

use Illuminate\Console\Command;
use Kern\Companies\Sources\Onrc\ImportAuthorizedCaen;

/**
 * Load every company's authorised activities from the ONRC OD_CAEN_AUTORIZAT file (~440 MB, ~15M rows).
 * Heavy by nature; skips itself when the published file has not changed.
 */
final class ImportAuthorizedCaenCommand extends Command
{
    use PrintsRefusals;

    protected $signature = 'companies:import-authorized-caen';

    protected $description = 'Load every company authorised activity from ONRC OD_CAEN_AUTORIZAT.';

    public function handle(ImportAuthorizedCaen $import): int
    {
        return $this->printingRefusals(function () use ($import): int {
            $run = $import->import();

            $this->info("Authorized CAEN: {$run->status->value} — {$run->rows_written} rows (resource {$run->resource_id}).");

            return self::SUCCESS;
        });
    }
}
