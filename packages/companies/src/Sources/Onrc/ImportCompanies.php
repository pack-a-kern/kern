<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Onrc;

use Illuminate\Support\Carbon;
use Kern\Companies\Config\BulkSourceConfig;
use Kern\Companies\Config\DataGovConfig;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Ingestion\CompanyStandings;
use Kern\Companies\Ingestion\IngestionLedger;
use Kern\Companies\Ingestion\RunResult;
use Kern\Companies\Ingestion\StagingTable;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Reference\PlaceNames;
use Kern\Companies\Reference\ReferenceData;
use Kern\Companies\Reference\TabularReader;
use Kern\Companies\Sources\DataGov\BulkFetch;
use Kern\Companies\Sources\DataGov\CkanClient;
use Kern\Companies\Sources\DataGov\FetchedResource;
use Kern\Companies\Sources\DataGov\Freshness;
use Kern\Companies\Support\FiscalCode;
use Kern\Companies\Support\RegisterField;
use RuntimeException;

/**
 * Load the company base record from the ONRC open dataset's `OD_FIRME` file (ADR 0032): one row per company
 * — its name, registration number, legal form and registered office. The file is ~650 MB, so it is streamed
 * into the database in batches; it never sits in memory. A row with no fiscal code (CUI 0 — a sole trader)
 * is skipped: the record is keyed by CUI.
 *
 * The file is merged, not upserted ({@see CompanyMerge}): only new and changed companies are written, and
 * those the file no longer lists are marked `missing_since`. This import owns identity and address. It does
 * not touch `status` on an existing company (the state import owns that — run it first, and a company added
 * here takes its standing as it is inserted) or `caen_code` (ANAF's, or the authorised-activity import's).
 */
final readonly class ImportCompanies
{
    public function __construct(
        private CkanClient $ckan,
        private BulkFetch $fetch,
        private IngestionLedger $ledger,
        private CompanyMerge $merge,
        private DataGovConfig $dataGov,
        private BulkSourceConfig $onrc,
        private PlaceNames $places,
        private ReferenceData $references,
        private CompanyStandings $standings,
    ) {
    }

    /**
     * @param  int|null  $maxMissingPercent  this run only: the largest share of the companies the file may leave
     *     unlisted, for an edition known to drop many; null keeps the configured guard
     * @param  bool  $force  read the file even when it is the one already read — after the companies were cleared,
     *     or the way it is read changed
     */
    public function import(?int $maxMissingPercent = null, bool $force = false): SourceRun
    {
        $this->references->require(SourceName::Onrc);

        return $this->ledger->capture(SourceName::Onrc, function (SourceRun $run) use ($maxMissingPercent, $force): RunResult {
            $found = $this->ckan->locate($this->onrc->datasetQuery, 'od_firme', $this->onrc->formatPreference, $this->onrc->publishers)
                ?? throw new RuntimeException("No ONRC dataset with an OD_FIRME file found for '{$this->onrc->datasetQuery}'.");

            [, $firme] = $found;
            $last = $this->ledger->lastSuccessForResource(SourceName::Onrc, $firme->resourceId);

            if (! $force && Freshness::unchanged($firme, $last)) {
                return RunResult::skippedUnchanged($firme);
            }

            $fetched = $this->fetch->fetch($firme, 'datagov/onrc');

            // Every company the merge adds or rewrites is stamped with it, which is how the standings below find them.
            $now = Carbon::now()->toDateTimeString();

            try {
                $changes = $this->merge->merge(
                    $this->ledger->counting($run, $this->companies($fetched)),
                    $fetched->evidenceKey,
                    $now,
                    $maxMissingPercent ?? $this->dataGov->snapshotMaxRemovedPercent,
                );
            } finally {
                $this->fetch->cleanup($fetched);
            }

            // A company's place may have moved, and a SEAP party takes its place from its company's.
            $this->places->placeParties();
            // A new company has no standing yet, and one that moved register takes its new number's. Only those the
            // merge touched: the others' standing did not move, and going over all four million read the register
            // from disk on a server with a small database — longer than the import's time limit.
            $this->standings->refreshTouchedAt($now);

            return RunResult::merged($changes, $firme, $fetched->evidenceKey);
        });
    }

    /**
     * The file's companies, each a row of {@see CompanyMerge::COLUMNS} and its place in the file, a batch at a
     * time — its county and locality, as the file spells them, turned into their spelling's id.
     *
     * @return iterable<list<array<string, scalar|null>>>
     */
    private function companies(FetchedResource $fetched): iterable
    {
        $batch = [];
        $line = 0;

        foreach (TabularReader::rows($fetched->localPath, $fetched->ref->format, $this->onrc->delimiter) as $row) {
            $cui = FiscalCode::normalize($row['cui'] ?? null);

            if ($cui === null) {
                continue;
            }

            $batch[] = [
                'cui' => $cui,
                'reg_com' => RegisterField::text($row['cod_inmatriculare'] ?? '', 24),
                'name' => RegisterField::text($row['denumire'] ?? '', 255) ?? '',
                'legal_form' => RegisterField::text($row['forma_juridica'] ?? '', 32),
                'county_name' => RegisterField::text($row['adr_judet'] ?? '', 64),
                'locality_name' => RegisterField::text($row['adr_localitate'] ?? '', 120),
                'address' => self::address($row),
                'postal_code' => RegisterField::postalCode($row['adr_cod_postal'] ?? ''),
                'registered_at' => self::date($row['data_inmatriculare'] ?? ''),
                StagingTable::LINE => ++$line,
            ];

            if (count($batch) >= $this->dataGov->writeChunk) {
                yield $this->places->pointAtPlaces($batch);
                $batch = [];
            }
        }

        if ($batch !== []) {
            yield $this->places->pointAtPlaces($batch);
        }
    }

    /** @param  array<string, string>  $row */
    private static function address(array $row): ?string
    {
        $parts = array_filter([
            trim($row['adr_den_strada'] ?? ''),
            RegisterField::labelled('nr.', $row['adr_den_nr_strada'] ?? ''),
            RegisterField::labelled('bl.', $row['adr_bloc'] ?? ''),
            RegisterField::labelled('sc.', $row['adr_scara'] ?? ''),
            RegisterField::labelled('et.', $row['adr_etaj'] ?? ''),
            RegisterField::labelled('ap.', $row['adr_apartament'] ?? ''),
            RegisterField::labelled('sector', $row['adr_sector'] ?? ''),
            trim($row['adr_completare'] ?? ''),
        ], static fn (string $part): bool => $part !== '');

        return RegisterField::text(implode(', ', $parts), 255);
    }



    private static function date(string $value): ?string
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        try {
            $date = Carbon::createFromFormat('!d/m/Y', $value);
        } catch (\Throwable) {
            return null;
        }

        return $date?->format('Y-m-d');
    }
}
