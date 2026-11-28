<?php

declare(strict_types=1);

namespace Kern\TaxRomania\StatementImport\Services;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Str;
use Kern\TaxRomania\StatementImport\Jobs\ProposeRowCategories;
use Kern\TaxRomania\StatementImport\Models\StatementImport;

/**
 * Starts the model round for a staged import — or records that there is none to make, when
 * classification is switched off for this installation.
 *
 * Extracted from {@see \Kern\TaxRomania\StatementImport\Actions\ApplyColumnMapping} so the payee gate
 * can begin the same round a moment later. Mapping used to start it the instant the rows were staged;
 * the optional payee-cleaning pre-step now sits in front, and the round begins when the person passes
 * the gate — one spelling of "begin the calls", reached from both the clean job's end and the skip
 * path.
 *
 * Switched off, the round is recorded as over here rather than queued and discovered: a job that
 * would read the same setting and immediately write `TURNED_OFF` only made a person watch "waiting
 * for suggestions" until a worker picked it up, to be told what this already knew.
 */
final readonly class BeginCounterpartyClassification
{
    public function __construct(private ConfigRepository $config)
    {
    }

    public function __invoke(StatementImport $import, ?string $actorId): void
    {
        if (! $this->config->boolean('ai.statements.classification.enabled')) {
            $import->startClassification((string) Str::uuid(), 0, 0, ProposeRowCategories::TURNED_OFF);

            return;
        }

        // The actor travels with it: the job reads this person's tags and remembered answers, and a
        // queue worker has no one bound until it is told who.
        $import->queueClassification();

        ProposeRowCategories::dispatch($import->id, $actorId);
    }
}
