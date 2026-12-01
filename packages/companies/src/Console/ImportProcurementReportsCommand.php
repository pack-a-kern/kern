<?php

declare(strict_types=1);

namespace Kern\Companies\Console;

use Illuminate\Console\Command;
use Kern\Companies\Sources\ELicitatie\ImportProcurementReports;

/**
 * Load a year of SEAP procurement history from ADR's "Achiziții publice {year}" open data (the quarterly
 * direct-acquisition and contract reports). Omit --year for the latest published year.
 */
final class ImportProcurementReportsCommand extends Command
{
    protected $signature = 'companies:import-procurement-reports {--year= : A past year to backfill; omit for the latest}';

    protected $description = 'Load a year of SEAP procurement (direct acquisitions + contracts) from ADR open data.';

    public function handle(ImportProcurementReports $import): int
    {
        $year = $this->option('year');

        if ($year !== null && ! ctype_digit((string) $year)) {
            $this->error('--year must be a four-digit year.');

            return self::INVALID;
        }

        $written = $import->import($year === null ? null : (int) $year);

        $this->info("Procurement reports: {$written} records written.");

        return self::SUCCESS;
    }
}
