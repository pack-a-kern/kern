<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Mfinante;

use Illuminate\Support\Carbon;
use Kern\Companies\Config\BulkSourceConfig;
use Kern\Companies\Config\DataGovConfig;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Ingestion\BulkUpsert;
use Kern\Companies\Ingestion\IngestionLedger;
use Kern\Companies\Ingestion\RunResult;
use Kern\Companies\Models\Payer;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Reference\PlaceNames;
use Kern\Companies\Reference\SirutaPlaces;
use Kern\Companies\Reference\TabularReader;
use Kern\Companies\Sources\DataGov\BulkFetch;
use Kern\Companies\Sources\DataGov\CkanClient;
use Kern\Companies\Sources\DataGov\DatasetRef;
use Kern\Companies\Sources\DataGov\FetchedResource;
use Kern\Companies\Sources\DataGov\Freshness;
use Kern\Companies\Sources\DataGov\ResourceRef;
use Kern\Companies\Support\FiscalCode;
use Kern\Companies\Support\RegisterField;
use RuntimeException;

/**
 * Load the Ministry of Finance's taxpayer register — "Date de identificare plătitori", published yearly
 * (ADR 0032) — keeping every legal person (`TIP_CONTRIB` PJ) with where it is: the companies, and the public
 * institutions no trade register holds, which is what places a procurement authority. Natural persons (PF) are
 * passed over as they are read; none is ever written.
 *
 * An edition may be split into parts (`…_a`, `…_b`, by fiscal-code range) and republished — the same part as
 * `.csv` and `.txt`, byte for byte, and later as `…_actualizat_iulie` — so each part is read once, from its
 * newest file. The register is a snapshot: the parts are read together, each its own run, and afterwards a
 * payer no part listed is removed — unless that would remove more than `COMPANIES_DATAGOV_SNAPSHOT_MAX_REMOVED_PERCENT`
 * of the register, which reads as a broken edition and fails the run, removing nothing. An edition whose
 * parts are all unchanged is skipped.
 */
final readonly class ImportPayers
{
    /** The register's files: the name every edition's data files carry. */
    private const FILE_NEEDLE = 'identificare';

    private const PERSON_KIND = 'PJ';

    /** The one county with sectors, folded as {@see SirutaPlaces::fold()} folds it. */
    private const BUCHAREST = 'bucuresti';

    /** The columns a payer read again takes from the newer edition; the key and creation stay. */
    private const UPDATES = [
        'parent_cui', 'name', 'unit_kind', 'status_label', 'place_name_id', 'address', 'postal_code',
        'source_run_id', 'updated_at',
    ];

    public function __construct(
        private CkanClient $ckan,
        private BulkFetch $fetch,
        private IngestionLedger $ledger,
        private BulkUpsert $writer,
        private DataGovConfig $dataGov,
        private BulkSourceConfig $payers,
        private PlaceNames $places,
    ) {
    }

    /**
     * Import the latest edition, each part its own run.
     *
     * @return list<SourceRun>
     */
    public function import(): array
    {
        $parts = $this->parts($this->latest() ?? $this->ledger->refuse(
            SourceName::MfPayers,
            "No taxpayer register found for '{$this->payers->datasetQuery}'.",
        ));

        $unchanged = array_filter($parts, fn (ResourceRef $file): bool => Freshness::unchanged(
            $file,
            $this->ledger->lastSuccessForResource(SourceName::MfPayers, $file->resourceId),
        ));

        if (count($unchanged) === count($parts)) {
            return array_map(fn (ResourceRef $file): SourceRun => $this->ledger->capture(
                SourceName::MfPayers,
                static fn (): RunResult => RunResult::skippedUnchanged($file),
            ), $parts);
        }

        $runs = [];

        foreach ($parts as $i => $file) {
            $last = $i === count($parts) - 1;
            $runs[] = $this->ledger->capture(SourceName::MfPayers, function (SourceRun $run) use ($file, $last, &$runs): RunResult {
                $fetched = $this->fetch->fetch($file, 'datagov/mf-payers');

                try {
                    $written = $this->load($fetched, $run);
                } finally {
                    $this->fetch->cleanup($fetched);
                }

                if ($last) {
                    $this->prune([...array_map(static fn (SourceRun $earlier): string => $earlier->id, $runs), $run->id]);
                    $this->places->placeParties();
                }

                return RunResult::wrote($written, $file, $fetched->evidenceKey);
            });
        }

        return $runs;
    }

    /** The newest edition: the dataset for the latest year whose title names one. */
    private function latest(): ?DatasetRef
    {
        $latest = null;

        foreach ($this->ckan->datasets($this->payers->datasetQuery, $this->payers->publishers) as $dataset) {
            if ($dataset->year() !== null && $this->parts($dataset) !== [] && ($latest === null || $dataset->year() > $latest->year())) {
                $latest = $dataset;
            }
        }

        return $latest;
    }

    /**
     * Each part of the edition once, from its newest file in a configured format — a part being the file
     * name less its extension and any "actualizat …" suffix. A file listed with no address is not a file.
     *
     * @return list<ResourceRef>
     */
    private function parts(DatasetRef $dataset): array
    {
        $parts = [];

        foreach ($dataset->resources as $file) {
            $name = strtolower($file->fileName);

            if ($file->url === '' || ! str_contains($name, self::FILE_NEEDLE) || ! in_array($file->format, $this->payers->formatPreference, true)) {
                continue;
            }

            $part = (string) preg_replace(['/\.[a-z0-9]+$/', '/_*actualizat.*$/'], '', $name);
            $held = $parts[$part] ?? null;

            if ($held === null || (string) $file->lastModified > (string) $held->lastModified) {
                $parts[$part] = $file;
            }
        }

        ksort($parts);

        return array_values($parts);
    }

    /** Stream one part into the register a batch at a time; returns the payers written. */
    private function load(FetchedResource $fetched, SourceRun $run): int
    {
        $now = Carbon::now()->toDateTimeString();
        $stamp = ['source_run_id' => $run->id, 'created_at' => $now, 'updated_at' => $now];
        $table = (new Payer())->getTable();
        $batch = [];
        $written = 0;
        $checked = false;

        // The register quotes nothing: a quote is part of the name it is in.
        foreach (TabularReader::rows($fetched->localPath, $fetched->ref->format, $this->payers->delimiter, quoted: false) as $row) {
            if (! $checked && ! array_key_exists('cod_fiscal', $row)) {
                throw new RuntimeException("{$fetched->ref->fileName} has no 'cod_fiscal' column, so it is not the taxpayer register.");
            }

            $checked = true;
            $cui = ($row['tip_contrib'] ?? '') === self::PERSON_KIND ? FiscalCode::normalize($row['cod_fiscal']) : null;

            if ($cui === null) {
                continue;
            }

            $county = self::text($row['judet'] ?? '', 64);

            $batch[] = [
                'cui' => $cui,
                'parent_cui' => FiscalCode::normalize($row['cod_fiscal_parinte'] ?? null),
                'name' => self::text($row['denumire'] ?? '', 255) ?? $cui,
                'unit_kind' => self::text($row['tip_unitate'] ?? '', 32),
                'status_label' => self::text($row['stare'] ?? '', 64),
                'county_name' => $county,
                'locality_name' => self::locality($county, $row),
                'address' => self::address($row),
                'postal_code' => RegisterField::postalCode($row['cod_postal'] ?? ''),
            ] + $stamp;

            if (count($batch) >= $this->dataGov->writeChunk) {
                $written += $this->writer->write($table, $this->places->pointAtPlaces($batch), ['cui'], self::UPDATES);
                $batch = [];
            }
        }

        return $written + $this->writer->write($table, $this->places->pointAtPlaces($batch), ['cui'], self::UPDATES);
    }

    /**
     * Remove the payers no part of this edition listed — unless so many would go that the edition looks broken.
     *
     * @param  list<string>  $runs  this edition's runs
     */
    private function prune(array $runs): void
    {
        $total = Payer::query()->count();
        $stale = Payer::query()->whereNotIn('source_run_id', $runs);
        $removing = (clone $stale)->count();

        if ($total > 0 && $removing * 100 > $total * $this->dataGov->snapshotMaxRemovedPercent) {
            throw new RuntimeException(sprintf(
                'The edition would remove %d of %d payers (over %d%%), so it reads as broken; none was removed.',
                $removing,
                $total,
                $this->dataGov->snapshotMaxRemovedPercent,
            ));
        }

        $stale->delete();
    }

    /**
     * The locality as ONRC writes it: the register gives a Bucharest sector in a column of its own ("BUCURESTI",
     * "2"), so it joins the locality ("BUCURESTI Sectorul 2"). A sector anywhere but Bucharest is no sector.
     *
     * @param  array<string, string>  $row
     */
    private static function locality(?string $county, array $row): ?string
    {
        $locality = self::text($row['localitate'] ?? '', 120);
        $sector = trim($row['sector'] ?? '');

        if ($locality === null || preg_match('/^[1-6]$/', $sector) !== 1 || SirutaPlaces::fold($county) !== self::BUCHAREST) {
            return $locality;
        }

        return self::text("{$locality} Sectorul {$sector}", 120);
    }

    /** @param  array<string, string>  $row */
    private static function address(array $row): ?string
    {
        $parts = array_filter([
            trim($row['strada'] ?? ''),
            RegisterField::labelled('nr.', $row['nr'] ?? ''),
            RegisterField::labelled('bl.', $row['bloc'] ?? ''),
            RegisterField::labelled('sc.', $row['scara'] ?? ''),
            RegisterField::labelled('et.', $row['etaj'] ?? ''),
            RegisterField::labelled('ap.', $row['ap'] ?? ''),
            trim($row['detalii_adresa'] ?? ''),
        ], static fn (string $part): bool => $part !== '');

        return self::text(implode(', ', $parts), 255);
    }

    private static function text(string $value, int $max): ?string
    {
        return RegisterField::text(RegisterField::utf8($value), $max);
    }
}
