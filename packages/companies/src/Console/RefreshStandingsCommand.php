<?php

declare(strict_types=1);

namespace Kern\Companies\Console;

use Illuminate\Console\Command;
use Kern\Companies\Ingestion\CompanyStandings;

/**
 * Bring every company's stored standing up to date — what the imports and ANAF checks do as they write; run by
 * hand once, to fill a register imported before the standing was stored; with `--count`, only the active count
 * a page shows, after the cache lost it (a deploy step).
 */
final class RefreshStandingsCommand extends Command
{
    protected $signature = 'companies:refresh-standings {--count : Only count the active companies again, for a cache that lost the number}';

    protected $description = "Bring every company's stored standing (active, radiated…) up to date.";

    public function handle(CompanyStandings $standings): int
    {
        if ($this->option('count') === true) {
            $this->info("Active companies: {$standings->recount()}.");

            return self::SUCCESS;
        }

        $this->info("Standings: {$standings->refreshAll()} changed.");

        return self::SUCCESS;
    }
}
