<?php

declare(strict_types=1);

namespace Kern\Companies\Console;

use Illuminate\Console\Command;
use Kern\Companies\Sources\Onrc\ImportAuthorizedCaen;
use Kern\Companies\Sources\Onrc\ImportCompanies;
use Kern\Companies\Sources\Onrc\ImportCompanyStatus;

/**
 * Import the company base record from the ONRC open dataset: the states, then the firms (identity, registration,
 * address). `--only` runs one step, or the authorised activities (`caen`, OD_CAEN_AUTORIZAT, ~440 MB, ~15M rows),
 * which are otherwise their own command, {@see ImportOnrcActivitiesCommand}: the three together outran one task's
 * time limit, and a failure could not say which had stopped. Each step skips itself when its published file has not
 * changed, so a day ONRC published nothing reads nothing.
 */
final class ImportOnrcCommand extends Command
{
    use PrintsRefusals;

    protected $signature = 'companies:import-onrc
        {--only= : "status", "firme" or "caen"; the states then the firms when omitted (the activities: companies:import-onrc-activities)}
        {--max-removed-percent= : This run only: the largest share (0-100) of the states, or of the companies, the files may remove — for an edition known to change many}
        {--force : Read the firm register even if it is the file already read (after clearing the companies, or a change to how it is read)}';

    protected $description = 'Import the company base record (identity, address, standing) from the ONRC open dataset.';

    public function handle(ImportCompanies $firme, ImportCompanyStatus $status, ImportAuthorizedCaen $caen): int
    {
        $only = $this->option('only');

        if ($only !== null && ! in_array($only, ['status', 'firme', 'caen'], true)) {
            $this->error('--only must be "status", "firme" or "caen".');

            return self::FAILURE;
        }

        $limit = $this->option('max-removed-percent');

        if ($limit !== null && (! ctype_digit((string) $limit) || (int) $limit > 100)) {
            $this->error('--max-removed-percent must be a whole number from 0 to 100.');

            return self::FAILURE;
        }

        $limit = $limit === null ? null : (int) $limit;

        return $this->printingRefusals(function () use ($caen, $firme, $limit, $only, $status): int {
            // States first: a company the firm register adds then takes its standing as it is inserted.
            if ($only === null || $only === 'status') {
                $run = $status->import($limit);
                $this->info("ONRC states: {$run->status->value} — " . ($run->message ?? "{$run->rows_written} rows"));
            }

            if ($only === null || $only === 'firme') {
                $run = $firme->import($limit, (bool) $this->option('force'));
                $this->info("ONRC firms: {$run->status->value} — " . ($run->message ?? "{$run->rows_written} rows"));
            }

            if ($only === 'caen') {
                $run = $caen->import();
                $this->info("ONRC authorised activities: {$run->status->value} — " . ($run->message ?? "{$run->rows_written} rows"));
            }

            return self::SUCCESS;
        });
    }
}
