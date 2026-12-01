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
 * Closes the payee gate and opens the categorization gate on the names as they are. The close is a
 * compare-and-set under the row lock: only a gate still waiting is closed, and only the winner of a
 * race opens the next gate — so continuing twice, or continuing while a clean is being started, does
 * not open it twice.
 */
final readonly class SkipPayeeClean
{
    public function __construct(private BeginCounterpartyClassification $beginClassification)
    {
    }

    public function __invoke(StatementImport $import): void
    {
        if (! $import->status->isOpen()) {
            throw ImportNotOpenException::forImport($import->id);
        }

        $closed = $import->transitionPayeeGateIfAwaiting(static fn (array $gate): array => [
            'state' => 'skipped',
            'done' => $gate['done'] ?? 0,
            'total' => $gate['total'] ?? 0,
            'changed' => $gate['changed'] ?? null,
        ]);

        if (! $closed) {
            return;
        }

        // The round is not started here now — the categorization gate opens, and the person chooses
        // the mode. The actor that starts it travels with that choice, not with the skip.
        ($this->beginClassification)($import);

        StatementImportChanged::dispatch($import->id, $import->tax_subject_id, $import->status);
    }
}
