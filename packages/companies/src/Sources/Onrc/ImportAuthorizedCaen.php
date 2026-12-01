<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Onrc;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Kern\Companies\Config\BulkSourceConfig;
use Kern\Companies\Config\DataGovConfig;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Ingestion\IngestionLedger;
use Kern\Companies\Ingestion\RunResult;
use Kern\Companies\Models\CompanyCaen;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Reference\TabularReader;
use Kern\Companies\Sources\DataGov\BulkFetch;
use Kern\Companies\Sources\DataGov\CkanClient;
use Kern\Companies\Sources\DataGov\FetchedResource;
use Kern\Companies\Sources\DataGov\Freshness;
use RuntimeException;

/**
 * Load every *authorised* activity of every company from the ONRC `OD_CAEN_AUTORIZAT` file (ADR 0032) —
 * `COD_INMATRICULARE^COD_CAEN_AUTORIZAT^VER_CAEN_AUTORIZAT`, caret-delimited. This is the big one (~440 MB,
 * ~15 million rows), so it streams and batches like the rest and never loads whole.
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
        private DataGovConfig $dataGov,
        private BulkSourceConfig $onrc,
    ) {
    }

    public function import(): SourceRun
    {
        return $this->ledger->capture(SourceName::CaenAuthorized, function (): RunResult {
            $found = $this->ckan->locate($this->onrc->datasetQuery, 'od_caen_autorizat', $this->onrc->formatPreference)
                ?? throw new RuntimeException("No ONRC dataset with an OD_CAEN_AUTORIZAT file found for '{$this->onrc->datasetQuery}'.");

            [, $file] = $found;
            $last = $this->ledger->lastSuccessForResource(SourceName::CaenAuthorized, $file->resourceId);

            if (Freshness::unchanged($file, $last)) {
                return RunResult::skippedUnchanged($file->resourceId, $file->lastModified);
            }

            $fetched = $this->fetch->fetch($file, 'onrc');

            try {
                $written = $this->load($fetched);
            } finally {
                $this->fetch->cleanup($fetched);
            }

            return RunResult::wrote($written, $file->sizeBytes, $file->resourceId, $file->lastModified, $fetched->evidenceKey);
        });
    }

    private function load(FetchedResource $fetched): int
    {
        $now = Carbon::now()->toDateTimeString();
        $buffer = [];
        $written = 0;

        foreach (TabularReader::rows($fetched->localPath, $fetched->ref->format, $this->onrc->delimiter) as $row) {
            $reg = trim((string) ($row['cod_inmatriculare'] ?? ''));
            $code = trim((string) ($row['cod_caen_autorizat'] ?? ''));

            if ($reg === '' || $code === '') {
                continue;
            }

            $buffer[] = [
                'id' => (string) Str::orderedUuid(),
                'reg_com' => mb_substr($reg, 0, 32),
                'caen_code' => mb_substr($code, 0, 8),
                'caen_version' => mb_substr(trim((string) ($row['ver_caen_autorizat'] ?? '')), 0, 8),
                'source' => SourceName::CaenAuthorized->value,
                'created_at' => $now,
                'updated_at' => $now,
            ];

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

        CompanyCaen::query()->upsert($rows, ['reg_com', 'caen_code', 'caen_version'], ['source', 'updated_at']);

        return count($rows);
    }
}
