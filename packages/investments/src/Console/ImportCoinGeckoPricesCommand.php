<?php

declare(strict_types=1);

namespace Kern\Investments\Console;

use Illuminate\Console\Command;
use Kern\Investments\Services\CoinGeckoImport;

/** Every known coin's price, as CoinGecko gives it now — every hour. */
final class ImportCoinGeckoPricesCommand extends Command
{
    protected $signature = 'kern:investments:import-coingecko-prices';

    protected $description = 'Read the price of every coin on the market from CoinGecko.';

    public function handle(CoinGeckoImport $import): int
    {
        foreach ($import->prices() as $line) {
            $this->line($line);
        }

        return self::SUCCESS;
    }
}
