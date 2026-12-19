<?php

declare(strict_types=1);

namespace Kern\Investments\Console;

use Illuminate\Console\Command;
use Kern\Investments\Services\CoinGeckoImport;

/** The coins CoinGecko lists by market value, and their prices — once a day. */
final class ImportCoinGeckoListingCommand extends Command
{
    protected $signature = 'kern:investments:import-coingecko-listing';

    protected $description = 'Read the coins CoinGecko lists by market value, each with its price.';

    public function handle(CoinGeckoImport $import): int
    {
        foreach ($import->listing() as $line) {
            $this->line($line);
        }

        return self::SUCCESS;
    }
}
