<?php

declare(strict_types=1);

namespace App\Companies;

use Kern\Companies\CompaniesModule;
use Kern\Companies\Ingestion\IngestionLedger;
use Kern\Operations\Events\TaskRunAbandoned;

/**
 * A companies task ended from outside — at its time limit, or found abandoned after a restart — leaves the import
 * steps it had open reading `running` for ever: the Imports screen showed a firm register "running, 0 rows" hours
 * after anything was. They are closed as failed, saying why. Every companies task runs on the one long-task worker,
 * one at a time, so what is still open since that run started was that run's.
 */
final readonly class CloseAbandonedImportSteps
{
    public function handle(TaskRunAbandoned $event): void
    {
        if ($event->module === CompaniesModule::NAME) {
            IngestionLedger::closeAbandoned($event->startedAt);
        }
    }
}
