<?php

declare(strict_types=1);

namespace Kern\TaxRomania\StatementImport\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Kern\Platform\Tenancy\TenantContext;
use Kern\TaxRomania\StatementImport\Events\StatementImportChanged;
use Kern\TaxRomania\StatementImport\Exceptions\PayeeCleanUnavailableException;
use Kern\TaxRomania\StatementImport\Models\StatementImport;
use Kern\TaxRomania\StatementImport\Services\BeginCounterpartyClassification;
use Kern\TaxRomania\StatementImport\Services\CleanImportPayees;

/**
 * One import's optional payee-cleaning pass, run in the background with the screen following along.
 *
 * ## Why a job
 *
 * A statement's names go out to the cleaner and every changed row is re-encrypted and re-indexed —
 * work that is quick for a few hundred rows but not something to hold a request open for, and it
 * reports progress the review screen draws as a bar. It runs on the same long-running queue the
 * commit uses ({@see \Kern\TaxRomania\StatementImport\Jobs\CommitStatementImport}), so a large
 * statement is not killed by the default queue's sixty-second timeout.
 *
 * ## The actor and the hand-off
 *
 * The person who asked for the cleaning travels with it: reading and writing the subject's own rows
 * needs a bound tenant, as the classifier job's does. When the cleaning finishes, the categorization
 * gate opens — on the tidied names — for the person to pick how to ask. If the cleaner cannot be
 * reached the gate is marked failed and nothing is classified: the person can try again or go on
 * without it, and the names are left exactly as they were.
 */
final class CleanImportPayeesJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    /** One attempt: a cleaner that refused once will refuse again, and the person can ask afresh. */
    public int $tries = 1;

    public int $timeout;

    public function __construct(
        private readonly string $importId,
        private readonly string $subjectId,
        private readonly string $actorId,
    ) {
        $this->timeout = config()->integer('statement_import.commit.timeout_seconds');
        $this->onQueue(config()->string('statement_import.commit.queue'));
    }

    public function handle(
        CleanImportPayees $cleaner,
        BeginCounterpartyClassification $beginClassification,
        TenantContext $tenant,
    ): void {
        $tenant->authorizeAndActivate($this->actorId, $this->subjectId);

        $import = StatementImport::query()->findOrFail($this->importId);

        $total = 0;

        try {
            $summary = $cleaner->clean($import, function (int $done, int $rows) use ($import, &$total): void {
                $total = $rows;
                $import->advancePayeeClean($done, $rows);
                StatementImportChanged::dispatch($import->id, $import->tax_subject_id, $import->status);
            });
        } catch (PayeeCleanUnavailableException) {
            $import->closePayeeGate('failed');
            StatementImportChanged::dispatch($import->id, $import->tax_subject_id, $import->status);

            return;
        }

        $import->finishPayeeClean($summary['changed'], $total);
        StatementImportChanged::dispatch($import->id, $import->tax_subject_id, $import->status);

        // The categorization gate now opens on the cleaned names — the person picks how to ask.
        ($beginClassification)($import);
        StatementImportChanged::dispatch($import->id, $import->tax_subject_id, $import->status);
    }
}
