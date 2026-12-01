<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Onrc;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Kern\Companies\Config\BulkSourceConfig;
use Kern\Companies\Config\DataGovConfig;
use Kern\Companies\Enums\CompanyStatus;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Ingestion\IngestionLedger;
use Kern\Companies\Ingestion\RunResult;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Reference\TabularReader;
use Kern\Companies\Sources\DataGov\BulkFetch;
use Kern\Companies\Sources\DataGov\CkanClient;
use Kern\Companies\Sources\DataGov\FetchedResource;
use Kern\Companies\Sources\DataGov\Freshness;
use Kern\Companies\Support\FiscalCode;
use RuntimeException;

/**
 * Load the company base record from the ONRC open dataset's `OD_FIRME` file (ADR 0032): one row per company
 * — its name, registration number, legal form and registered office. The file is ~650 MB, so it is streamed
 * and written in batches; it never sits in memory. A row with no fiscal code (CUI 0 — a sole trader) is
 * skipped: the record is keyed by CUI.
 *
 * This import owns identity and address. It does not touch `status` (the firm-state import owns that) or
 * `caen_code` (ANAF's principal activity, or the authorised-activity import, owns that): on a re-run those
 * columns are left as they were, while identity, address and `last_seen_at` are refreshed. `status` is set
 * to `unknown` only when the row is first inserted, an honest placeholder until the state import fills it.
 */
final readonly class ImportCompanies
{
    /** The columns a re-import refreshes; identity's first sighting, its status and its activity are not among them. */
    private const UPDATE_COLUMNS = [
        'reg_com', 'name', 'legal_form', 'county_name', 'locality_name',
        'address', 'postal_code', 'registered_at', 'source', 'raw_object_key', 'last_seen_at', 'updated_at',
    ];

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
            $dataset = $this->ckan->findDataset($this->onrc->datasetQuery)
                ?? throw new RuntimeException("No ONRC dataset found for '{$this->onrc->datasetQuery}'.");

            $firme = $dataset->resource('od_firme', $this->onrc->formatPreference)
                ?? throw new RuntimeException('The ONRC dataset carries no OD_FIRME file.');

            $last = $this->ledger->lastSuccessForResource(SourceName::Onrc, $firme->resourceId);

            if (Freshness::unchanged($firme, $last)) {
                return RunResult::skippedUnchanged($firme->resourceId, $firme->lastModified);
            }

            $fetched = $this->fetch->fetch($firme, 'onrc');

            try {
                $written = $this->load($fetched);
            } finally {
                $this->fetch->cleanup($fetched);
            }

            return RunResult::wrote($written, $firme->sizeBytes, $firme->resourceId, $firme->lastModified, $fetched->evidenceKey);
        });
    }

    private function load(FetchedResource $fetched): int
    {
        $now = Carbon::now();
        $stamp = $now->toDateTimeString();
        $buffer = [];
        $written = 0;

        foreach (TabularReader::rows($fetched->localPath, $fetched->ref->format, $this->onrc->delimiter) as $row) {
            $cui = FiscalCode::normalize($row['cui'] ?? null);

            if ($cui === null || $cui === '0') {
                continue;
            }

            $buffer[] = [
                'id' => (string) Str::orderedUuid(),
                'cui' => $cui,
                'reg_com' => self::text($row['cod_inmatriculare'] ?? '', 24),
                'name' => self::text($row['denumire'] ?? '', 255) ?? '',
                'legal_form' => self::text($row['forma_juridica'] ?? '', 32),
                'status' => CompanyStatus::Unknown->value,
                'county_name' => self::text($row['adr_judet'] ?? '', 64),
                'locality_name' => self::text($row['adr_localitate'] ?? '', 120),
                'address' => self::address($row),
                'postal_code' => self::postalCode($row['adr_cod_postal'] ?? ''),
                'registered_at' => self::date($row['data_inmatriculare'] ?? ''),
                'source' => SourceName::Onrc->value,
                'raw_object_key' => $fetched->evidenceKey,
                'first_seen_at' => $stamp,
                'last_seen_at' => $stamp,
                'created_at' => $stamp,
                'updated_at' => $stamp,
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

        Company::query()->upsert($rows, ['cui'], self::UPDATE_COLUMNS);

        return count($rows);
    }

    /**
     * The registered office, assembled from the address parts into one readable line, each labelled as the
     * register does, the empties dropped.
     *
     * @param  array<string, string>  $row
     */
    private static function address(array $row): ?string
    {
        $parts = array_filter([
            trim($row['adr_den_strada'] ?? ''),
            self::labelled('nr.', $row['adr_den_nr_strada'] ?? ''),
            self::labelled('bl.', $row['adr_bloc'] ?? ''),
            self::labelled('sc.', $row['adr_scara'] ?? ''),
            self::labelled('et.', $row['adr_etaj'] ?? ''),
            self::labelled('ap.', $row['adr_apartament'] ?? ''),
            self::labelled('sector', $row['adr_sector'] ?? ''),
            trim($row['adr_completare'] ?? ''),
        ], static fn (string $part): bool => $part !== '');

        return self::text(implode(', ', $parts), 255);
    }

    private static function labelled(string $label, string $value): string
    {
        $value = trim($value);

        return $value === '' ? '' : "{$label} {$value}";
    }

    private static function text(string $value, int $max): ?string
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        return mb_substr($value, 0, $max);
    }

    private static function postalCode(string $value): ?string
    {
        $value = trim($value);

        // A register writes '0' for "none"; keep only a real code.
        return ($value === '' || $value === '0') ? null : mb_substr($value, 0, 12);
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

        return $date === false ? null : $date->format('Y-m-d');
    }
}
