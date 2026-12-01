<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Onrc;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Kern\Companies\Config\BulkSourceConfig;
use Kern\Companies\Config\DataGovConfig;
use Kern\Companies\Enums\CaenRevision;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Ingestion\IngestionLedger;
use Kern\Companies\Ingestion\RunResult;
use Kern\Companies\Models\CaenCode;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Reference\TabularReader;
use Kern\Companies\Sources\DataGov\BulkFetch;
use Kern\Companies\Sources\DataGov\CkanClient;
use Kern\Companies\Sources\DataGov\DatasetRef;
use Kern\Companies\Sources\DataGov\FetchedResource;
use Kern\Companies\Sources\DataGov\Freshness;
use RuntimeException;

/**
 * Load the CAEN activity nomenclature from the ONRC open dataset's `N_CAEN` file (ADR 0032). That file is
 * the reliable, current source — it carries both the revision in force (Versiunea 2008 = CAEN Rev.2) and
 * its successor (Versiunea 2025 = Rev.3), each row tagged with a version GUID that `N_VERSIUNE_CAEN`
 * decodes. Both revisions land in `ext_caen_codes`, told apart by `revision`, so a query phrased in either
 * reaches a company coded in that one. The file names are the source's own structure and live here, as the
 * ANAF field paths do; only the dataset search is configured.
 */
final readonly class ImportCaenCodes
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
        return $this->ledger->capture(SourceName::Caen, function (): RunResult {
            $query = $this->onrc->nomenclatureQuery
                ?? throw new RuntimeException('COMPANIES_ONRC_NOMENCLATURE_QUERY must be set to find the CAEN nomenclature.');

            $found = $this->ckan->locate($query, 'n_caen', $this->onrc->formatPreference)
                ?? throw new RuntimeException("No ONRC nomenclature dataset with an N_CAEN file found for '{$query}'.");

            [$dataset, $caen] = $found;
            $last = $this->ledger->lastSuccessForResource(SourceName::Caen, $caen->resourceId);

            if (Freshness::unchanged($caen, $last)) {
                return RunResult::skippedUnchanged($caen->resourceId, $caen->lastModified);
            }

            $versions = $this->versionMap($dataset);
            $fetched = $this->fetch->fetch($caen, 'onrc');

            try {
                $written = $this->load($fetched, $versions);
            } finally {
                $this->fetch->cleanup($fetched);
            }

            return RunResult::wrote($written, $caen->sizeBytes, $caen->resourceId, $caen->lastModified, $fetched->evidenceKey);
        });
    }

    /**
     * @return array<string, CaenRevision>  version GUID (upper-case) → the revision it is
     */
    private function versionMap(DatasetRef $dataset): array
    {
        $ref = $dataset->resource('n_versiune_caen', $this->onrc->formatPreference);

        if ($ref === null) {
            throw new RuntimeException('The ONRC dataset carries no N_VERSIUNE_CAEN file to decode CAEN versions.');
        }

        $fetched = $this->fetch->fetch($ref, 'onrc');
        $map = [];

        try {
            foreach (TabularReader::rows($fetched->localPath, $ref->format, $this->onrc->delimiter) as $row) {
                $revision = self::revision((string) ($row['descriere'] ?? ''));
                $guid = strtoupper(trim((string) ($row['id_versiune'] ?? '')));

                if ($revision !== null && $guid !== '') {
                    $map[$guid] = $revision;
                }
            }
        } finally {
            $this->fetch->cleanup($fetched);
        }

        return $map;
    }

    /**
     * @param  array<string, CaenRevision>  $versions
     */
    private function load(FetchedResource $fetched, array $versions): int
    {
        $now = Carbon::now()->toDateTimeString();
        $buffer = [];
        $written = 0;

        foreach (TabularReader::rows($fetched->localPath, $fetched->ref->format, $this->onrc->delimiter) as $row) {
            $revision = $versions[strtoupper(trim((string) ($row['id_versiune'] ?? '')))] ?? null;
            $node = self::node($row);

            if ($revision === null || $node === null) {
                continue;
            }

            [$code, $kind, $parent] = $node;

            $buffer[] = [
                'id' => (string) Str::orderedUuid(),
                'revision' => $revision->value,
                'code' => $code,
                'kind' => $kind,
                'parent_code' => $parent,
                'label' => (string) ($row['denumire'] ?? ''),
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

        CaenCode::query()->upsert($rows, ['revision', 'code'], ['kind', 'parent_code', 'label', 'updated_at']);

        return count($rows);
    }

    /**
     * The deepest level a row carries, as (code, kind, parent-code). N_CAEN rows are classes with their
     * ancestry filled, but a header row at a shallower level is placed at that level just the same.
     *
     * @param  array<string, string>  $row
     * @return array{0: string, 1: string, 2: ?string}|null
     */
    private static function node(array $row): ?array
    {
        $section = trim($row['sectiunea'] ?? '');
        $subsection = trim($row['subsectiunea'] ?? '');
        $division = trim($row['diviziunea'] ?? '');
        $group = trim($row['grupa'] ?? '');
        $class = trim($row['clasa'] ?? '');

        return match (true) {
            $class !== '' => [$class, 'class', $group !== '' ? $group : null],
            $group !== '' => [$group, 'group', $division !== '' ? $division : null],
            $division !== '' => [$division, 'division', $subsection !== '' ? $subsection : ($section !== '' ? $section : null)],
            $subsection !== '' => [$subsection, 'subsection', $section !== '' ? $section : null],
            $section !== '' => [$section, 'section', null],
            default => null,
        };
    }

    private static function revision(string $description): ?CaenRevision
    {
        $text = mb_strtolower($description);

        return match (true) {
            str_contains($text, '2024'), str_contains($text, '2025') => CaenRevision::Rev3,
            str_contains($text, '2008') => CaenRevision::Rev2,
            default => null, // Versiunea 1998 / 2003 are pre-Rev.2 and not part of the record
        };
    }
}
