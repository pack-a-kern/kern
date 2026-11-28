<?php

declare(strict_types=1);

namespace Kern\TaxRomania\StatementImport\Actions;

use Kern\TaxRomania\StatementImport\Events\StatementImportChanged;
use Kern\TaxRomania\StatementImport\Exceptions\ImportNotOpenException;
use Kern\TaxRomania\StatementImport\Jobs\CleanImportPayeesJob;
use Kern\TaxRomania\StatementImport\Models\StatementImport;

/**
 * The person at the gate chose to clean the statement's payee names.
 *
 * Marks the gate as cleaning — so the screen shows the bar the moment they click, before a worker has
 * picked the job up — and queues the pass. Idempotent: a second click while a round is already
 * cleaning, done or skipped does nothing, because only a gate still waiting on a choice may start one.
 */
final readonly class StartPayeeClean
{
    public function __invoke(StatementImport $import, string $actorId): void
    {
        if (! $import->status->isOpen()) {
            throw ImportNotOpenException::forImport($import->id);
        }

        if (! $import->payeeGateAwaiting()) {
            return;
        }

        $import->beginPayeeClean(0);

        CleanImportPayeesJob::dispatch($import->id, $import->tax_subject_id, $actorId);

        StatementImportChanged::dispatch($import->id, $import->tax_subject_id, $import->status);
    }
}
