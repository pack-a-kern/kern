<?php

declare(strict_types=1);

namespace Kern\Companies\Console;

use Illuminate\Console\Command;
use Kern\Companies\Sources\Seap\ImportSeapReports;

/**
 * Load a year of SEAP procurement from ADR's "Achiziții publice {year}" open data — the quarterly reports of
 * procedures, contracts, contract changes and direct acquisitions. Omit --year for the latest published year.
 */
final class ImportProcurementReportsCommand extends Command
{
    use PrintsRefusals;

    protected $signature = 'companies:import-procurement-reports
        {--year= : A past year to backfill; omit for the latest}
        {--force : Read every file again, even one unchanged since it was last read}';

    protected $description = 'Load a year of SEAP procurement (procedures, contracts, changes, direct acquisitions) from ADR open data, then work out the totals and rankings again.';

    public function handle(ImportSeapReports $import): int
    {
        $year = $this->option('year');

        if ($year !== null && ! ctype_digit((string) $year)) {
            $this->error('--year must be a four-digit year.');

            return self::INVALID;
        }

        return $this->printingRefusals(function () use ($import, $year): int {
            $written = $import->import($year === null ? null : (int) $year, (bool) $this->option('force'));

            $this->info("Procurement reports: {$written} rows written.");

            return self::SUCCESS;
        });
    }
}
