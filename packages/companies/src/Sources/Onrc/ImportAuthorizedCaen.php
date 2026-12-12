<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Onrc;

use Generator;
use Illuminate\Support\Carbon;
use Kern\Companies\Config\BulkSourceConfig;
use Kern\Companies\Config\DataGovConfig;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Ingestion\IngestionLedger;
use Kern\Companies\Ingestion\RunResult;
use Kern\Companies\Ingestion\SnapshotChanges;
use Kern\Companies\Ingestion\SnapshotSync;
use Kern\Companies\Models\CompanyCaen;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Reference\ReferenceData;
use Kern\Companies\Reference\TabularReader;
use Kern\Companies\Sources\DataGov\BulkFetch;
use Kern\Companies\Sources\DataGov\CkanClient;
use Kern\Companies\Sources\DataGov\FetchedResource;
use Kern\Companies\Sources\DataGov\Freshness;
use RuntimeException;

/**
 * Load every *authorised* activity of every company from the ONRC `OD_CAEN_AUTORIZAT` file (ADR 0032) —
 * `COD_INMATRICULARE^COD_CAEN_AUTORIZAT^VER_CAEN_AUTORIZAT`, caret-delimited. This is the big one (~440 MB,
 * ~20 million rows), so it streams in batches and never loads whole; and since each edition is the complete
 * list, the table is synced to it — what the file dropped leaves the table — writing only what changed.
 *
 * It keys by registration number (`reg_com`), not CUI: resolving every row to a CUI would mean the whole
 * register in memory or a lookup per row, and `ext_companies` already joins on `reg_com`. `VER_CAEN_AUTORIZAT`
 * is the CAEN edition code (`N_VERSIUNE_CAEN`: "2" = Rev.2, "3" = Rev.3), kept verbatim as `caen_version`;
 * a Rev.2/Rev.3 query maps onto it rather than this import flattening the editions on the way in.
 */
final readonly class ImportAuthorizedCaen
{
    public function __construct(
        private CkanClient $ckan,
        private BulkFetch $fetch,
        private IngestionLedger $ledger,
        private SnapshotSync $sync,
        private DataGovConfig $dataGov,
        private BulkSourceConfig $onrc,
        private ReferenceData $references,
    ) {
    }

    public function import(): SourceRun
    {
        $this->references->require(SourceName::CaenAuthorized);

        return $this->ledger->capture(SourceName::CaenAuthorized, function (SourceRun $run): RunResult {
            $found = $this->ckan->locate($this->onrc->datasetQuery, 'od_caen_autorizat', $this->onrc->formatPreference, $this->onrc->publishers)
                ?? throw new RuntimeException("No ONRC dataset with an OD_CAEN_AUTORIZAT file found for '{$this->onrc->datasetQuery}'.");

            [, $file] = $found;
            $last = $this->ledger->lastSuccessForResource(SourceName::CaenAuthorized, $file->resourceId);

            if (Freshness::unchanged($file, $last)) {
                return RunResult::skippedUnchanged($file);
            }

            $fetched = $this->fetch->fetch($file, 'datagov/onrc');

            try {
                $changes = $this->load($run, $fetched);
            } finally {
                $this->fetch->cleanup($fetched);
            }

            return RunResult::synced($changes, $file, $fetched->evidenceKey);
        });
    }

    /**
     * The file is the whole of the table: an activity it no longer lists is one the company gave up, so the
     * table is made equal to it ({@see SnapshotSync}) rather than added to.
     */
    private function load(SourceRun $run, FetchedResource $fetched): SnapshotChanges
    {
        $now = Carbon::now()->toDateTimeString();

        return $this->sync->sync(
            (new CompanyCaen())->getTable(),
            ['reg_com', 'caen_code', 'caen_version'],
            $this->ledger->counting($run, $this->batches($fetched)),
            ['source' => SourceName::CaenAuthorized->value, 'created_at' => $now, 'updated_at' => $now],
            $this->dataGov->snapshotMaxRemovedPercent,
        );
    }

    /**
     * The file's rows as their key, a write batch at a time, never the whole file in memory. Only the key:
     * the rest of a row is made in SQL, for the rows that turn out to be new.
     *
     * @return Generator<int, list<array<string, string>>>
     */
    private function batches(FetchedResource $fetched): Generator
    {
        $buffer = [];

        foreach (TabularReader::rows($fetched->localPath, $fetched->ref->format, $this->onrc->delimiter) as $row) {
            $reg = trim((string) ($row['cod_inmatriculare'] ?? ''));
            $code = trim((string) ($row['cod_caen_autorizat'] ?? ''));

            if ($reg === '' || $code === '') {
                continue;
            }

            $buffer[] = [
                'reg_com' => mb_substr($reg, 0, 32),
                'caen_code' => mb_substr($code, 0, 8),
                'caen_version' => mb_substr(trim((string) ($row['ver_caen_autorizat'] ?? '')), 0, 8),
            ];

            if (count($buffer) >= $this->dataGov->writeChunk) {
                yield $buffer;
                $buffer = [];
            }
        }

        if ($buffer !== []) {
            yield $buffer;
        }
    }
}
