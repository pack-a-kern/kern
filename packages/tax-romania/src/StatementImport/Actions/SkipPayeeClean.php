<?php

declare(strict_types=1);

namespace Kern\TaxRomania\StatementImport\Actions;

use Kern\TaxRomania\StatementImport\Events\StatementImportChanged;
use Kern\TaxRomania\StatementImport\Exceptions\ImportNotOpenException;
use Kern\TaxRomania\StatementImport\Models\StatementImport;
use Kern\TaxRomania\StatementImport\Services\BeginCounterpartyClassification;

/**
 * The person at the gate chose to go on without cleaning — or to continue after a clean could not be
 * reached.
 *
 * Closes the gate and begins the model round the mapping used to start, on the names as they are.
 * Idempotent in the same way as {@see StartPayeeClean}: only a gate still open is closed and a round
 * begun, so continuing twice does not start the round twice.
 */
final readonly class SkipPayeeClean
{
    public function __construct(private BeginCounterpartyClassification $beginClassification)
    {
    }

    public function __invoke(StatementImport $import, ?string $actorId): void
    {
        if (! $import->status->isOpen()) {
            throw ImportNotOpenException::forImport($import->id);
        }

        if (! $import->payeeGateAwaiting()) {
            return;
        }

        $import->closePayeeGate('skipped');

        ($this->beginClassification)($import, $actorId);

        StatementImportChanged::dispatch($import->id, $import->tax_subject_id, $import->status);
    }
}
