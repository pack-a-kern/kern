<?php

declare(strict_types=1);

namespace Kern\Companies\Reference;

use Closure;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Sources\Mfinante\ImportPayers;
use Kern\Companies\Sources\Onrc\ImportCaenCodes;
use Kern\Companies\Sources\Siruta\ImportSiruta;
use Throwable;

/**
 * Load the reference data ({@see ReferenceData}) in one go: SIRUTA and its coordinates, then CAEN, then the
 * taxpayer register. Each keeps its own run, file and evidence, and each skips a file unchanged since it last
 * read it, so a run that finds nothing new costs a few requests. One failing does not stop the others: they are
 * all tried, and the first failure is raised after — every one is already in the ledger.
 */
final readonly class ImportReferences
{
    public function __construct(
        private ImportSiruta $siruta,
        private ImportCaenCodes $caen,
        private ImportPayers $payers,
    ) {
    }

    /** @return list<SourceRun> the runs, in order */
    public function import(): array
    {
        /** @var list<Closure(): list<SourceRun>> $steps */
        $steps = [
            fn (): array => array_values(array_filter($this->siruta->import())),
            fn (): array => [$this->caen->import()],
            fn (): array => $this->payers->import(),
        ];

        $runs = [];
        $failure = null;

        foreach ($steps as $step) {
            try {
                array_push($runs, ...$step());
            } catch (Throwable $exception) {
                $failure ??= $exception;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }

        return $runs;
    }
}
