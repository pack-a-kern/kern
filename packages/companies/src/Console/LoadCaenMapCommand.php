<?php

declare(strict_types=1);

namespace Kern\Companies\Console;

use Illuminate\Console\Command;
use Kern\Companies\Reference\LoadCaenCorrespondence;
use Throwable;

/**
 * Load the CAEN revision-to-revision correspondence from a CSV (see the README for its shape).
 */
final class LoadCaenMapCommand extends Command
{
    protected $signature = 'companies:load-caen-map {file : path to the CAEN correspondence CSV}';

    protected $description = 'Load the CAEN Rev.2 ↔ Rev.3 correspondence from a CSV.';

    public function handle(LoadCaenCorrespondence $loader): int
    {
        try {
            $count = $loader->load((string) $this->argument('file'));
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Loaded {$count} correspondence(s).");

        return self::SUCCESS;
    }
}
