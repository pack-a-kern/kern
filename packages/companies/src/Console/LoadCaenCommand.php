<?php

declare(strict_types=1);

namespace Kern\Companies\Console;

use Illuminate\Console\Command;
use Kern\Companies\Reference\LoadCaen;
use Throwable;

/**
 * Load a revision of the CAEN activity nomenclature from a CSV (see the README for its shape).
 */
final class LoadCaenCommand extends Command
{
    protected $signature = 'companies:load-caen {file : path to the CAEN CSV}';

    protected $description = 'Load a CAEN activity nomenclature (Rev.2 or Rev.3) from a CSV.';

    public function handle(LoadCaen $loader): int
    {
        try {
            $count = $loader->load((string) $this->argument('file'));
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Loaded {$count} CAEN code(s).");

        return self::SUCCESS;
    }
}
