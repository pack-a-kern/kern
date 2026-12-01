<?php

declare(strict_types=1);

namespace Kern\Companies\Console;

use Illuminate\Console\Command;
use Kern\Companies\Sources\Onrc\ImportCompanies;
use Kern\Companies\Sources\Onrc\ImportCompanyStatus;

/**
 * Import the company base record from the ONRC open dataset: the firms (identity, registration, address),
 * then their standing. `--only` runs one step; by default both run, firms first so the standing has rows to
 * attach to. Each step skips itself when its published file has not changed.
 */
final class ImportOnrcCommand extends Command
{
    protected $signature = 'companies:import-onrc {--only= : "firme" or "status"; both when omitted}';

    protected $description = 'Import the company base record (identity, address, standing) from the ONRC open dataset.';

    public function handle(ImportCompanies $firme, ImportCompanyStatus $status): int
    {
        $only = $this->option('only');

        if ($only !== null && ! in_array($only, ['firme', 'status'], true)) {
            $this->error('--only must be "firme" or "status".');

            return self::FAILURE;
        }

        if ($only === null || $only === 'firme') {
            $run = $firme->import();
            $this->info("ONRC firms: {$run->status->value} — {$run->rows_written} rows (resource {$run->resource_id}).");
        }

        if ($only === null || $only === 'status') {
            $run = $status->import();
            $this->info("ONRC status: {$run->status->value} — {$run->rows_written} companies updated.");
        }

        return self::SUCCESS;
    }
}
