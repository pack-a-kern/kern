<?php

declare(strict_types=1);

namespace Kern\TaxRomania\StatementImport\Actions;

use Kern\TaxRomania\StatementImport\Enums\ClassificationMode;
use Kern\TaxRomania\StatementImport\Events\StatementImportChanged;
use Kern\TaxRomania\StatementImport\Exceptions\ImportNotOpenException;
use Kern\TaxRomania\StatementImport\Jobs\ProposeRowCategories;
use Kern\TaxRomania\StatementImport\Models\StatementImport;

/**
 * The person at the categorization gate chose how the statement is put to the model, and the round
 * begins.
 *
 * The move from `pending` to the chosen mode is a compare-and-set under the row lock, as the payee
 * gate's is: only a gate still waiting is moved, and only the winner of a race starts the round — so a
 * double-click, or two tabs, does not start it twice. The actor that clicked travels with the round,
 * because the queued job reads this person's tags and remembered answers and a worker is bound to
 * nobody until told.
 */
final readonly class ChooseCategorizationMode
{
    public function __invoke(StatementImport $import, ClassificationMode $mode, ?string $actorId): void
    {
        if (! $import->status->isOpen()) {
            throw ImportNotOpenException::forImport($import->id);
        }

        if (! $import->chooseCategorizationMode($mode)) {
            return;
        }

        ProposeRowCategories::dispatch($import->id, $actorId, $mode);

        StatementImportChanged::dispatch($import->id, $import->tax_subject_id, $import->status);
    }
}
