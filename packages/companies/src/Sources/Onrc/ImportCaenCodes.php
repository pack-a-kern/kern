<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Onrc;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Kern\Companies\Config\BulkSourceConfig;
use Kern\Companies\Config\DataGovConfig;
use Kern\Companies\Enums\CaenRevision;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Ingestion\BulkUpsert;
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
        private BulkUpsert $writer,
        private DataGovConfig $dataGov,
        private BulkSourceConfig $onrc,
    ) {
    }

    public function import(): SourceRun
    {
        return $this->ledger->capture(SourceName::Caen, function (): RunResult {
            $query = $this->onrc->nomenclatureQuery
                ?? throw new RuntimeException('COMPANIES_ONRC_NOMENCLATURE_QUERY must be set to find the CAEN nomenclature.');

            $found = $this->ckan->locate($query, 'n_caen', $this->onrc->formatPreference, $this->onrc->publishers)
                ?? throw new RuntimeException("No ONRC nomenclature dataset with an N_CAEN file found for '{$query}'.");

            [$dataset, $caen] = $found;
            $last = $this->ledger->lastSuccessForResource(SourceName::Caen, $caen->resourceId);

            if (Freshness::unchanged($caen, $last)) {
                return RunResult::skippedUnchanged($caen);
            }

            $versions = $this->versionMap($dataset);
            $fetched = $this->fetch->fetch($caen, 'datagov/onrc');

            try {
                $written = $this->load($fetched, $versions);
            } finally {
                $this->fetch->cleanup($fetched);
            }

            return RunResult::wrote($written, $caen, $fetched->evidenceKey);
        });
    }

    /**
     * `N_VERSIUNE_CAEN` is `COD^DESCRIERE` — "2" Versiunea 2008, "3" Versiunea 2025 — and `N_CAEN` names its
     * edition by that code. Decoded by the description, so the record does not depend on which number the
     * register gives an edition; the 1998 and 2003 editions are pre-Rev.2 and not kept.
     *
     * @return array<string, CaenRevision>  edition code → the revision it is
     */
    private function versionMap(DatasetRef $dataset): array
    {
        $ref = $dataset->resource('n_versiune_caen', $this->onrc->formatPreference);

        if ($ref === null) {
            throw new RuntimeException('The ONRC dataset carries no N_VERSIUNE_CAEN file to decode CAEN versions.');
        }

        $fetched = $this->fetch->fetch($ref, 'datagov/onrc');
        $map = [];

        try {
            foreach (TabularReader::rows($fetched->localPath, $ref->format, $this->onrc->delimiter) as $row) {
                $revision = self::revision((string) ($row['descriere'] ?? ''));
                $code = trim((string) ($row['cod'] ?? ''));

                if ($revision !== null && $code !== '') {
                    $map[$code] = $revision;
                }
            }
        } finally {
            $this->fetch->cleanup($fetched);
        }

        if ($map === []) {
            throw new RuntimeException('N_VERSIUNE_CAEN names neither the 2008 nor the 2025 edition (expected COD^DESCRIERE); its layout may have changed.');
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
            $revision = $versions[trim((string) ($row['versiune_caen'] ?? ''))] ?? null;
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

        $written += $this->flush($buffer);

        // A nomenclature with no Rev.2 or Rev.3 code in it is not an empty edition but a file read wrongly —
        // a renamed column would otherwise pass as a success that wrote nothing.
        if ($written === 0) {
            throw new RuntimeException('N_CAEN gave no Rev.2 or Rev.3 code (expected SECTIUNEA…CLASA, DENUMIRE, VERSIUNE_CAEN); its layout may have changed.');
        }

        return $written;
    }

    /**
     * @param  list<array<string, scalar|null>>  $rows
     */
    private function flush(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        return $this->writer->write((new CaenCode())->getTable(), $rows, ['revision', 'code'], ['kind', 'parent_code', 'label', 'updated_at']);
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
