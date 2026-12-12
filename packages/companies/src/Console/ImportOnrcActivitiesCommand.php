<?php

declare(strict_types=1);

namespace Kern\Companies\Console;

use Illuminate\Console\Command;
use Kern\Companies\Sources\Onrc\ImportAuthorizedCaen;

/**
 * Import every firm's authorised activities from the ONRC open dataset (OD_CAEN_AUTORIZAT, ~440 MB, ~15M rows): a
 * task of its own, after the firms ({@see ImportOnrcCommand}), so each has the whole of a task's time limit and a
 * failure names which. Skipped when the published file has not changed.
 */
final class ImportOnrcActivitiesCommand extends Command
{
    use PrintsRefusals;

    protected $signature = 'companies:import-onrc-activities';

    protected $description = 'Import the companies\' authorised activities (CAEN) from the ONRC open dataset.';

    public function handle(ImportAuthorizedCaen $caen): int
    {
        return $this->printingRefusals(function () use ($caen): int {
            $run = $caen->import();
            $this->info("ONRC authorised activities: {$run->status->value} — " . ($run->message ?? "{$run->rows_written} rows"));

            return self::SUCCESS;
        });
    }
}
