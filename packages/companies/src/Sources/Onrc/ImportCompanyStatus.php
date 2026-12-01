<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Onrc;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Kern\Companies\Config\BulkSourceConfig;
use Kern\Companies\Config\DataGovConfig;
use Kern\Companies\Enums\CompanyStatus;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Ingestion\IngestionLedger;
use Kern\Companies\Ingestion\RunResult;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Reference\TabularReader;
use Kern\Companies\Sources\DataGov\BulkFetch;
use Kern\Companies\Sources\DataGov\CkanClient;
use Kern\Companies\Sources\DataGov\FetchedResource;
use Kern\Companies\Sources\DataGov\Freshness;
use RuntimeException;

/**
 * Set each company's standing from the ONRC open dataset's `OD_STARE_FIRMA` file (registration number →
 * state code), the codes decoded by `N_STARE_FIRMA` (ADR 0032). The register's many state words are reduced
 * to the short {@see CompanyStatus} the record keeps, while the register's own word is kept beside it as
 * `status_label`. The file keys by registration number, so it joins to the company by `reg_com`; the base
 * import (keyed by CUI) must have run first.
 *
 * The update is grouped, never one query per company: within each streamed batch the registration numbers
 * are grouped by the standing they resolve to, and each group is one `WHERE reg_com IN (...)` update — plain
 * SQL that runs the same on Postgres and SQLite.
 */
final readonly class ImportCompanyStatus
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
        return $this->ledger->capture(SourceName::Onrc, function (): RunResult {
            $found = $this->ckan->locate($this->onrc->datasetQuery, 'od_stare_firma', $this->onrc->formatPreference)
                ?? throw new RuntimeException("No ONRC dataset with an OD_STARE_FIRMA file found for '{$this->onrc->datasetQuery}'.");

            [, $state] = $found;
            $last = $this->ledger->lastSuccessForResource(SourceName::Onrc, $state->resourceId);

            if (Freshness::unchanged($state, $last)) {
                return RunResult::skippedUnchanged($state->resourceId, $state->lastModified);
            }

            $labels = $this->stateLabels();
            $fetched = $this->fetch->fetch($state, 'onrc');

            try {
                $written = $this->apply($fetched, $labels);
            } finally {
                $this->fetch->cleanup($fetched);
            }

            return RunResult::wrote($written, $state->sizeBytes, $state->resourceId, $state->lastModified, $fetched->evidenceKey);
        });
    }

    /**
     * The firm-state decoder lives in ONRC's companion "Nomenclatoare…" dataset, not beside OD_STARE_FIRMA,
     * so it is discovered by its own query.
     *
     * @return array<string, string>  state code → its register word
     */
    private function stateLabels(): array
    {
        $query = $this->onrc->nomenclatureQuery
            ?? throw new RuntimeException('COMPANIES_ONRC_NOMENCLATURE_QUERY must be set to decode firm states.');

        $found = $this->ckan->locate($query, 'n_stare_firma', $this->onrc->formatPreference)
            ?? throw new RuntimeException("No ONRC nomenclature dataset with an N_STARE_FIRMA file found for '{$query}'.");

        [, $ref] = $found;
        $fetched = $this->fetch->fetch($ref, 'onrc');
        $labels = [];

        try {
            foreach (TabularReader::rows($fetched->localPath, $ref->format, $this->onrc->delimiter) as $row) {
                $code = trim((string) ($row['cod'] ?? ''));

                if ($code !== '') {
                    $labels[$code] = trim((string) ($row['denumire'] ?? ''));
                }
            }
        } finally {
            $this->fetch->cleanup($fetched);
        }

        return $labels;
    }

    /**
     * @param  array<string, string>  $labels
     */
    private function apply(FetchedResource $fetched, array $labels): int
    {
        $now = Carbon::now()->toDateTimeString();
        $buffer = [];
        $written = 0;

        foreach (TabularReader::rows($fetched->localPath, $fetched->ref->format, $this->onrc->delimiter) as $row) {
            $reg = trim((string) ($row['cod_inmatriculare'] ?? ''));
            $code = trim((string) ($row['cod'] ?? ''));

            if ($reg === '') {
                continue;
            }

            $buffer[] = [$reg, $labels[$code] ?? ''];

            if (count($buffer) >= $this->dataGov->writeChunk) {
                $written += $this->flush($buffer, $now);
                $buffer = [];
            }
        }

        return $written + $this->flush($buffer, $now);
    }

    /**
     * @param  list<array{0: string, 1: string}>  $pairs  (reg_com, register word)
     */
    private function flush(array $pairs, string $now): int
    {
        if ($pairs === []) {
            return 0;
        }

        // Group the batch's registration numbers by the standing (and the exact word) they resolve to, so
        // each distinct standing is one IN-list update rather than a query per company.
        $groups = [];
        foreach ($pairs as [$reg, $label]) {
            $status = self::status($label)->value;
            $groups[$status . "\0" . $label][] = $reg;
        }

        $affected = 0;
        foreach ($groups as $key => $regs) {
            [$status, $label] = explode("\0", $key, 2);

            $affected += DB::table('ext_companies')
                ->whereIn('reg_com', $regs)
                ->update([
                    'status' => $status,
                    'status_label' => $label === '' ? null : $label,
                    'status_as_of' => $now,
                    'updated_at' => $now,
                ]);
        }

        return $affected;
    }

    /**
     * Reduce the register's state word to the standing the record keeps. Matched on the word, not the code,
     * so a renamed or added code still lands in the right bucket; an unrecognised word is honestly `unknown`.
     */
    private static function status(string $word): CompanyStatus
    {
        $text = mb_strtolower($word);

        return match (true) {
            str_contains($text, 'radiere'), str_contains($text, 'radiat') => CompanyStatus::Radiated,
            str_contains($text, 'insolven'), str_contains($text, 'faliment'), str_contains($text, 'reorganizare judiciar') => CompanyStatus::Insolvent,
            str_contains($text, 'dizolv') => CompanyStatus::Dissolving,
            str_contains($text, 'suspend'), str_contains($text, 'întrerup'), str_contains($text, 'intrerup') => CompanyStatus::Suspended,
            str_contains($text, 'funcțiune'), str_contains($text, 'functiune') => CompanyStatus::Active,
            default => CompanyStatus::Unknown,
        };
    }
}
