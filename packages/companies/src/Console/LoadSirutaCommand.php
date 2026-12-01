<?php

declare(strict_types=1);

namespace Kern\Companies\Console;

use Illuminate\Console\Command;
use Kern\Companies\Reference\LoadSiruta;
use Throwable;

/**
 * Load the SIRUTA territorial nomenclature from a CSV the operator prepared (see the README for its shape).
 */
final class LoadSirutaCommand extends Command
{
    protected $signature = 'companies:load-siruta {file : path to the SIRUTA CSV}';

    protected $description = 'Load the SIRUTA territorial nomenclature from a CSV.';

    public function handle(LoadSiruta $loader): int
    {
        try {
            $count = $loader->load((string) $this->argument('file'));
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Loaded {$count} territorial unit(s).");

        return self::SUCCESS;
    }
}
