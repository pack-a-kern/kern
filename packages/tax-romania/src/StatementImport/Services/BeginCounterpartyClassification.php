<?php

declare(strict_types=1);

namespace Kern\TaxRomania\StatementImport\Services;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Str;
use Kern\TaxRomania\StatementImport\Jobs\ProposeRowCategories;
use Kern\TaxRomania\StatementImport\Models\StatementImport;

/**
 * Opens the categorization gate for a staged import — or records that there is no round to make, when
 * classification is switched off for this installation.
 *
 * Reached from both the clean job's end and the skip path, once the person is past the payee gate. It
 * used to start the model round itself; now a second gate sits here, so the person chooses how the
 * statement is put to the model — one answer per payee, or one per transaction — the way they chose
 * whether to clean the names. The round begins from that choice, in
 * {@see \Kern\TaxRomania\StatementImport\Actions\ChooseCategorizationMode}.
 *
 * Switched off, the round is recorded as over here rather than gated and discovered: a gate offering a
 * choice that changes nothing, over a model that will never be asked, only made a person pick before
 * being shown a review with no suggestions in it.
 */
final readonly class BeginCounterpartyClassification
{
    public function __construct(private ConfigRepository $config)
    {
    }

    public function __invoke(StatementImport $import): void
    {
        if (! $this->config->boolean('ai.statements.classification.enabled')) {
            $import->startClassification((string) Str::uuid(), 0, 0, ProposeRowCategories::TURNED_OFF);

            return;
        }

        // Hold at the gate rather than start at once: the person chooses how the statement is put to
        // the model — one answer per payee, or one per transaction — the way they chose whether to
        // clean the names a step earlier. The round itself begins from the choice, in
        // {@see \Kern\TaxRomania\StatementImport\Actions\ChooseCategorizationMode}.
        $import->awaitCategorizationChoice();
    }
}
