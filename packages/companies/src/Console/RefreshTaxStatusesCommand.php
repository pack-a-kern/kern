<?php

declare(strict_types=1);

namespace Kern\Companies\Console;

use Illuminate\Console\Command;
use Kern\Companies\Sources\Anaf\RefreshDueTaxStatuses;
use Throwable;

/**
 * One round of the background tax-status refresh — the companies whose ANAF snapshot is missing or past its
 * life, a configured number at a time. Meant to run often (TaxOS: every five minutes, as a task); a round with
 * nothing due does nothing.
 */
final class RefreshTaxStatusesCommand extends Command
{
    protected $signature = 'companies:refresh-tax-statuses';

    protected $description = 'Refresh the ANAF tax standing of the companies whose snapshot is missing or out of date.';

    public function handle(RefreshDueTaxStatuses $refresh): int
    {
        try {
            $run = $refresh->run();
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info($run === null ? 'Nothing due.' : (string) $run->message);

        return self::SUCCESS;
    }
}
