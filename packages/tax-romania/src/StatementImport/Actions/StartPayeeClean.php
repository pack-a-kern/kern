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
 * picked the job up — and queues the pass. The move to cleaning is a compare-and-set under the row
 * lock: only a gate still waiting on a choice is taken, and only the winner of a race queues a job, so
 * two near-simultaneous clicks cannot start the external clean (or, through it, the model round) twice.
 */
final readonly class StartPayeeClean
{
    public function __invoke(StatementImport $import, string $actorId): void
    {
        if (! $import->status->isOpen()) {
            throw ImportNotOpenException::forImport($import->id);
        }

        $started = $import->transitionPayeeGateIfAwaiting(static fn (array $gate): array => [
            'state' => 'cleaning', 'done' => 0, 'total' => 0, 'changed' => null,
        ]);

        if (! $started) {
            return;
        }

        CleanImportPayeesJob::dispatch($import->id, $import->tax_subject_id, $actorId);

        StatementImportChanged::dispatch($import->id, $import->tax_subject_id, $import->status);
    }
}
