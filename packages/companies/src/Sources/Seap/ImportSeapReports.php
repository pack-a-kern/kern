<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Seap;

use Illuminate\Database\DatabaseManager;
use Kern\Companies\Config\BulkSourceConfig;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Ingestion\BulkUpsert;
use Kern\Companies\Ingestion\IngestionLedger;
use Kern\Companies\Ingestion\RunResult;
use Kern\Companies\Models\SeapContract;
use Kern\Companies\Models\SeapContractLot;
use Kern\Companies\Models\SeapProcedure;
use Kern\Companies\Models\SeapProcedureLot;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Reference\PlaceNames;
use Kern\Companies\Reference\ReferenceData;
use Kern\Companies\Sources\DataGov\BulkFetch;
use Kern\Companies\Sources\DataGov\CkanClient;
use Kern\Companies\Sources\DataGov\DatasetRef;
use Kern\Companies\Sources\DataGov\Freshness;
use Kern\Companies\Sources\DataGov\ResourceRef;
use RuntimeException;
use Throwable;

/**
 * Load a year of public procurement from ADR's "Achiziții publice {year}" open data (ADR 0032): the quarterly
 * SEAP reports of procedures, contracts (with and without a call), contract changes, direct acquisitions and
 * direct-award notifications, each streamed into the record ({@see SeapReportLoader}).
 *
 * Only the configured streamable formats are read — ADR sometimes publishes a quarter as legacy binary `.xls`,
 * which cannot be streamed and is skipped. Each file is its own ledger run, so it is skipped when unchanged;
 * a year's files load procedures first. Once anything is written, contracts are linked to the procedures and
 * lots they name — whichever year's file brought either — direct acquisitions' values are checked
 * ({@see DirectAcquisitionValues}), and the per-company roll-up is rebuilt.
 */
final readonly class ImportSeapReports
{
    public function __construct(
        private CkanClient $ckan,
        private BulkFetch $fetch,
        private IngestionLedger $ledger,
        private BulkUpsert $writer,
        private SeapReportLoader $loader,
        private DirectAcquisitionValues $values,
        private ProcurementStats $stats,
        private ProcurementRollup $rollup,
        private PlaceNames $places,
        private DatabaseManager $db,
        private BulkSourceConfig $procurement,
        private ReferenceData $references,
    ) {
    }

    /**
     * Import a year of reports (the latest published year when none is named). Returns how many rows were
     * written across the year's files. `$force` reads every file again, changed or not — after a change in how
     * the reports are kept.
     */
    public function import(?int $forYear = null, bool $force = false): int
    {
        $this->references->require(SourceName::SeapOpenData);

        $dataset = $this->choose($forYear) ?? $this->ledger->refuse(SourceName::SeapOpenData, $forYear === null
            ? "No procurement dataset found for '{$this->procurement->datasetQuery}'."
            : "No procurement dataset for {$forYear}.");

        $references = new SeapReferences($this->writer);
        $written = 0;
        $failed = [];

        // A file that fails is its own failed run, and the year's other files are still read: one report ADR
        // published wrong never holds back the rest. The import fails at the end, once the others are in.
        foreach ($this->reports($dataset) as [$file, $kind]) {
            try {
                $run = $this->ledger->capture(
                    SourceName::SeapOpenData,
                    fn (SourceRun $run): RunResult => $this->importFile($file, $kind, $run, $references, $force),
                );
                $written += $run->rows_written;
            } catch (Throwable $exception) {
                $failed[] = $exception;
            }
        }

        if ($written > 0) {
            $this->linkContracts();
            // Before the roll-up, which leaves out what this replaces or marks suspect.
            $this->values->check();
            $this->stats->rebuild();
            $this->places->placeParties();
        }

        // The totals and rankings move even on a day no report changed — the last twelve months move a day, and where
        // a party is follows the trade register, the taxpayer register and SIRUTA — so the latest year's import,
        // the daily one, builds them every time; a backfill only when it wrote. Last: it reads where each party is.
        // The records are in whatever it does: a failed build keeps the last one, the next run builds it again,
        // and the import is not marked failed for it.
        if ($written > 0 || $forYear === null) {
            try {
                $this->rollup->rebuild();
            } catch (Throwable $exception) {
                report($exception);
            }
        }

        if ($failed !== []) {
            throw count($failed) === 1 ? $failed[0] : new RuntimeException(
                sprintf('%d of the year\'s files failed; the first: %s', count($failed), $failed[0]->getMessage()),
                previous: $failed[0],
            );
        }

        return $written;
    }

    private function importFile(ResourceRef $file, SeapReportKind $kind, SourceRun $run, SeapReferences $references, bool $force): RunResult
    {
        if (! $force && Freshness::unchanged($file, $this->ledger->lastSuccessForResource(SourceName::SeapOpenData, $file->resourceId))) {
            return RunResult::skippedUnchanged($file);
        }

        $fetched = $this->fetch->fetch($file, 'datagov/seap');

        try {
            $read = $this->loader->kindOf($fetched, $kind);
            $rows = $this->loader->load($fetched, $read, $run, $references);
        } finally {
            $this->fetch->cleanup($fetched);
        }

        return RunResult::wrote($rows, $file, $fetched->evidenceKey, $read === $kind ? null : sprintf(
            'Read as %s: its columns are that report\'s, though its title says %s.',
            str_replace('_', ' ', $read->value),
            str_replace('_', ' ', $kind->value),
        ));
    }

    /**
     * The dataset's reports the record reads, each file once, in load order.
     *
     * @return list<array{0: ResourceRef, 1: SeapReportKind}>
     */
    private function reports(DatasetRef $dataset): array
    {
        $reports = [];

        foreach ($dataset->resources as $file) {
            $kind = in_array($file->format, $this->procurement->formatPreference, true) ? SeapReportKind::of($file) : null;

            if ($kind !== null) {
                $reports[$file->fileName] ??= [$file, $kind];
            }
        }

        $reports = array_values($reports);
        usort($reports, static fn (array $a, array $b): int => $a[1]->order() <=> $b[1]->order());

        return $reports;
    }

    /**
     * Point each contract not yet linked at the procedure its report names, then each of its lots at that
     * procedure's lot of the same number — one join each, never a query per contract. A contract whose
     * procedure no loaded year carries stays unlinked, keeping the notice it names.
     */
    private function linkContracts(): void
    {
        $connection = $this->db->connection();
        $grammar = $connection->getQueryGrammar();
        $contracts = $grammar->wrapTable((new SeapContract())->getTable());
        $lots = $grammar->wrapTable((new SeapContractLot())->getTable());
        $procedures = $grammar->wrapTable((new SeapProcedure())->getTable());
        $procedureLots = $grammar->wrapTable((new SeapProcedureLot())->getTable());

        // `update … from` joins once (Postgres; SQLite since 3.33).
        $connection->statement(
            "update {$contracts} set procedure_id = {$procedures}.id from {$procedures} "
            . "where {$procedures}.notice_no = {$contracts}.procedure_notice_no and {$contracts}.procedure_id is null",
        );
        $connection->statement(
            "update {$lots} set procedure_lot_id = {$procedureLots}.id from {$contracts}, {$procedureLots} "
            . "where {$contracts}.id = {$lots}.contract_id and {$procedureLots}.procedure_id = {$contracts}.procedure_id "
            . "and {$procedureLots}.lot_no = {$lots}.lot_no and {$lots}.procedure_lot_id is null",
        );
    }

    /** The dataset for `$forYear`, or — when that is null — the latest year on offer. */
    private function choose(?int $forYear): ?DatasetRef
    {
        $chosen = null;
        $year = -1;

        foreach ($this->ckan->datasets($this->procurement->datasetQuery, $this->procurement->publishers) as $dataset) {
            $found = $dataset->year();

            if ($found === null) {
                continue;
            }

            if ($forYear !== null ? $found === $forYear : $found > $year) {
                $year = $found;
                $chosen = $dataset;
            }
        }

        return $chosen;
    }
}
