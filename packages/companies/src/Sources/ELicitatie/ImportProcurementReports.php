<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\ELicitatie;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Kern\Companies\Config\BulkSourceConfig;
use Kern\Companies\Config\DataGovConfig;
use Kern\Companies\Enums\ProcurementKind;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Ingestion\IngestionLedger;
use Kern\Companies\Ingestion\RunResult;
use Kern\Companies\Models\CompanyProcurement;
use Kern\Companies\Reference\TabularReader;
use Kern\Companies\Sources\DataGov\BulkFetch;
use Kern\Companies\Sources\DataGov\CkanClient;
use Kern\Companies\Sources\DataGov\DatasetRef;
use Kern\Companies\Sources\DataGov\FetchedResource;
use Kern\Companies\Sources\DataGov\Freshness;
use Kern\Companies\Sources\DataGov\ResourceRef;
use RuntimeException;

/**
 * Load a year of public procurement from ADR's "Achiziții publice {year}" open data (ADR 0032) — the
 * quarterly SEAP reports on data.gov.ro: the direct acquisitions and the tender contracts, each a streamed
 * spreadsheet, into the one procurement table the live API also fills. This is the historical bulk; the API
 * importer fills the current quarter the reports have not caught up to yet.
 *
 * Only the streamable `.xlsx` quarters are read — ADR sometimes publishes a quarter as legacy binary `.xls`,
 * which cannot be streamed and is skipped (the API covers it). Each quarterly file is its own ledger run, so
 * it skips when unchanged. Rows dedupe with the API on `(kind, external_id)`, and the per-company roll-up is
 * recomputed once at the end for the companies the year touched.
 */
final readonly class ImportProcurementReports
{
    private const UPDATE_COLUMNS = [
        'public_code', 'object_name', 'cpv_code', 'cpv_label', 'supplier_cui', 'supplier_name',
        'authority_cui', 'authority_name', 'state_label', 'estimated_value_bani', 'closing_value_bani',
        'published_at', 'finalized_at', 'source', 'raw_object_key', 'updated_at',
    ];

    public function __construct(
        private CkanClient $ckan,
        private BulkFetch $fetch,
        private IngestionLedger $ledger,
        private DataGovConfig $dataGov,
        private ProcurementStatsRefresher $stats,
        private BulkSourceConfig $procurement,
    ) {
    }

    /**
     * Import a year of reports (the latest published year when none is named). Returns how many records were
     * written across the year's quarterly files.
     */
    public function import(?int $forYear = null): int
    {
        $dataset = $this->choose($forYear)
            ?? throw new RuntimeException($forYear === null
                ? "No procurement dataset found for '{$this->procurement->datasetQuery}'."
                : "No procurement dataset for {$forYear}.");

        $written = 0;
        $affected = [];
        $seen = [];

        foreach ($dataset->resources as $resource) {
            $kind = self::classify($resource);

            if ($kind === null || isset($seen[$resource->fileName])) {
                continue;
            }

            $seen[$resource->fileName] = true;

            $run = $this->ledger->capture(SourceName::SeapOpenData, function () use ($resource, $kind, &$affected): RunResult {
                $last = $this->ledger->lastSuccessForResource(SourceName::SeapOpenData, $resource->resourceId);

                if (Freshness::unchanged($resource, $last)) {
                    return RunResult::skippedUnchanged($resource->resourceId, $resource->lastModified);
                }

                $fetched = $this->fetch->fetch($resource, 'seap');

                try {
                    $rows = $this->load($fetched, $kind, $affected);
                } finally {
                    $this->fetch->cleanup($fetched);
                }

                return RunResult::wrote($rows, $resource->sizeBytes, $resource->resourceId, $resource->lastModified, $fetched->evidenceKey);
            });

            $written += $run->rows_written;
        }

        $this->stats->refresh(array_keys($affected), $this->dataGov->writeChunk);

        return $written;
    }

    /**
     * @param  array<string, true>  $affected  collects the supplier CUIs the file touched, by reference
     */
    private function load(FetchedResource $fetched, ProcurementKind $kind, array &$affected): int
    {
        $buffer = [];
        $written = 0;

        foreach (TabularReader::rows($fetched->localPath, $fetched->ref->format, $this->procurement->delimiter) as $row) {
            $record = $kind === ProcurementKind::DirectAcquisition
                ? SeapReport::directAcquisition($row, $fetched->evidenceKey)
                : SeapReport::contract($row, $fetched->evidenceKey);

            if ($record === null) {
                continue;
            }

            $now = Carbon::now()->toDateTimeString();
            $record['id'] = (string) Str::orderedUuid();
            $record['created_at'] = $now;
            $record['updated_at'] = $now;
            $buffer[] = $record;

            if ($record['supplier_cui'] !== null) {
                $affected[$record['supplier_cui']] = true;
            }

            if (count($buffer) >= $this->dataGov->writeChunk) {
                $written += $this->flush($buffer);
                $buffer = [];
            }
        }

        return $written + $this->flush($buffer);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function flush(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        CompanyProcurement::query()->upsert($rows, ['kind', 'external_id'], self::UPDATE_COLUMNS);

        return count($rows);
    }

    /**
     * The direct-acquisition and contract reports are streamable `.xlsx`; everything else in the dataset (the
     * notices, the announcements, the `.xls` quarters) is not a contract record we read.
     */
    private static function classify(ResourceRef $resource): ?ProcurementKind
    {
        if ($resource->format !== 'xlsx') {
            return null;
        }

        $name = mb_strtolower($resource->fileName);

        return match (true) {
            str_contains($name, 'achizitii-directe'), str_contains($name, 'achizitii directe') => ProcurementKind::DirectAcquisition,
            str_contains($name, 'contracte') => ProcurementKind::Tender,
            default => null,
        };
    }

    private function choose(?int $forYear): ?DatasetRef
    {
        $chosen = null;
        $year = -1;

        foreach ($this->ckan->datasets($this->procurement->datasetQuery) as $dataset) {
            if (preg_match('/(20\d{2})/', $dataset->title, $m) !== 1) {
                continue;
            }

            $found = (int) $m[1];

            if ($forYear !== null) {
                if ($found === $forYear) {
                    return $dataset;
                }

                continue;
            }

            if ($found > $year) {
                $year = $found;
                $chosen = $dataset;
            }
        }

        return $chosen;
    }
}
