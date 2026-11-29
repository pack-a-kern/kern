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
 * Closes the gate and begins the model round the mapping used to start, on the names as they are. The
 * close is a compare-and-set under the row lock, as {@see StartPayeeClean}'s start is: only a gate
 * still waiting is closed, and only the winner of a race begins the round — so continuing twice, or
 * continuing while a clean is being started, does not begin the round twice.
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

        $closed = $import->transitionPayeeGateIfAwaiting(static fn (array $gate): array => [
            'state' => 'skipped',
            'done' => $gate['done'] ?? 0,
            'total' => $gate['total'] ?? 0,
            'changed' => $gate['changed'] ?? null,
        ]);

        if (! $closed) {
            return;
        }

        ($this->beginClassification)($import, $actorId);

        StatementImportChanged::dispatch($import->id, $import->tax_subject_id, $import->status);
    }
}
