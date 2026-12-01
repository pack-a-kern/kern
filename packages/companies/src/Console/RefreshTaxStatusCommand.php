<?php

declare(strict_types=1);

namespace Kern\Companies\Console;

use Illuminate\Console\Command;
use Kern\Companies\Sources\Anaf\RefreshTaxStatus;
use Kern\Companies\Support\FiscalCode;
use Throwable;

/**
 * Refresh one company's tax standing from ANAF by hand — the same call a company page makes on demand.
 * `--force` fetches even when a fresh snapshot is held.
 */
final class RefreshTaxStatusCommand extends Command
{
    protected $signature = 'companies:refresh-tax {cui : the company CUI} {--force : fetch even if a fresh snapshot is held}';

    protected $description = "Refresh a company's VAT and activity standing from ANAF.";

    public function handle(RefreshTaxStatus $refresh): int
    {
        $cui = FiscalCode::normalize((string) $this->argument('cui'));

        if ($cui === null) {
            $this->error('The CUI must contain digits.');

            return self::FAILURE;
        }

        try {
            $status = $this->option('force') ? $refresh->refresh($cui) : $refresh->refreshIfStale($cui);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if ($status === null) {
            $this->warn("ANAF did not find CUI {$cui}.");

            return self::SUCCESS;
        }

        $this->info("CUI {$cui}: VAT " . ($status->vat_payer ? 'yes' : 'no')
            . ', inactive ' . ($status->inactive ? 'yes' : 'no')
            . ', e-Invoice ' . ($status->efactura ? 'yes' : 'no')
            . " (checked {$status->checked_at->toDateString()}).");

        return self::SUCCESS;
    }
}
