<?php

declare(strict_types=1);

namespace Kern\Companies\Console;

use Illuminate\Console\Command;
use Kern\Companies\Reference\ImportReferences;

final class ImportReferencesCommand extends Command
{
    use PrintsRefusals;

    protected $signature = 'companies:import-references';

    protected $description = 'Load the reference data every other import needs: SIRUTA (with GeoNames coordinates), CAEN and the taxpayer register.';

    public function handle(ImportReferences $import): int
    {
        return $this->printingRefusals(function () use ($import): int {
            foreach ($import->import() as $run) {
                $this->info("{$run->source}: {$run->status->value} — {$run->rows_written} row(s)" . ($run->resource_name === null ? '.' : " ({$run->resource_name})."));
            }

            return self::SUCCESS;
        });
    }
}
