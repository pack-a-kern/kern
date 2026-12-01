<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Mfinante;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Kern\Companies\Config\BulkSourceConfig;
use Kern\Companies\Config\DataGovConfig;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Ingestion\IngestionLedger;
use Kern\Companies\Ingestion\RunResult;
use Kern\Companies\Models\CompanyFinancial;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Reference\TabularReader;
use Kern\Companies\Sources\DataGov\BulkFetch;
use Kern\Companies\Sources\DataGov\CkanClient;
use Kern\Companies\Sources\DataGov\DatasetRef;
use Kern\Companies\Sources\DataGov\FetchedResource;
use Kern\Companies\Sources\DataGov\Freshness;
use Kern\Companies\Sources\DataGov\ResourceRef;
use Kern\Companies\Support\FiscalCode;
use RuntimeException;

/**
 * Load the yearly company accounts (bilanț) the Ministry of Finance publishes (ADR 0032). Each year is a
 * dataset; the figures for general companies are its `WEB_UU_AN…` pair — a `.txt` of data headed
 * `CUI,CAEN,I1…I20`, and a companion `.csv` *dictionary* that says what each `I` column is
 * (`Cifra de afaceri neta;i13`, …).
 *
 * The `I` columns are opaque and could be reordered between years, and each entity segment has its own
 * dictionary, so the mapping is **read from the dictionary at import time**, by matching the Ministry's
 * Romanian label, not hard-coded. The latest published year is taken unless one is named. Figures are whole
 * lei; a blank is null, never zero, and the net result may be negative. Written per (company, year).
 */
final readonly class ImportFinancials
{
    /** Our columns, each found in the dictionary by the start of the Ministry's label (accent-insensitive). */
    private const FIELDS = [
        'fixed_assets_lei' => 'active imobilizate',
        'current_assets_lei' => 'active circulante',
        'liabilities_lei' => 'datorii',
        'equity_lei' => 'capitaluri',
        'turnover_lei' => 'cifra de afaceri neta',
        'total_revenue_lei' => 'venituri totale',
        'total_expenses_lei' => 'cheltuieli totale',
        'gross_profit_lei' => 'profit brut',
        'net_profit_lei' => 'profit net',
        'net_loss_lei' => 'pierdere neta',
        'employees' => 'numar mediu de salariati',
    ];

    public function __construct(
        private CkanClient $ckan,
        private BulkFetch $fetch,
        private IngestionLedger $ledger,
        private DataGovConfig $dataGov,
        private BulkSourceConfig $mfinante,
    ) {
    }

    /**
     * Import a financial year. With no year the latest published one is taken; pass a year to backfill it —
     * each year is its own dataset, and the years accumulate (the write keys by company and year).
     */
    public function import(?int $forYear = null): SourceRun
    {
        return $this->ledger->capture(SourceName::MinisterulFinantelor, function () use ($forYear): RunResult {
            // Each year is its own dataset; with no year chosen, take the latest financial *year*, not the
            // most recently edited dataset (a prior year "actualizat" today would otherwise win over it).
            $chosen = $this->choose($forYear)
                ?? throw new RuntimeException($forYear === null
                    ? "No financial-statements dataset with a WEB_UU_AN file found for '{$this->mfinante->datasetQuery}'."
                    : "No financial-statements dataset for {$forYear} with a WEB_UU_AN file.");

            [$file, $year, $dataset] = $chosen;
            $last = $this->ledger->lastSuccessForResource(SourceName::MinisterulFinantelor, $file->resourceId);

            if (Freshness::unchanged($file, $last)) {
                return RunResult::skippedUnchanged($file->resourceId, $file->lastModified);
            }

            $columns = $this->fieldColumns($dataset);
            $fetched = $this->fetch->fetch($file, 'mfinante');

            try {
                $written = $this->load($fetched, $year, $columns);
            } finally {
                $this->fetch->cleanup($fetched);
            }

            return RunResult::wrote($written, $file->sizeBytes, $file->resourceId, $file->lastModified, $fetched->evidenceKey);
        });
    }

    /**
     * @param  array<string, string>  $columns  our column => the `I` column that holds it (e.g. turnover => 'i13')
     */
    private function load(FetchedResource $fetched, int $year, array $columns): int
    {
        $now = Carbon::now()->toDateTimeString();
        $buffer = [];
        $written = 0;

        foreach (TabularReader::rows($fetched->localPath, $fetched->ref->format, $this->mfinante->delimiter) as $row) {
            $cui = FiscalCode::normalize($row['cui'] ?? null);

            if ($cui === null || $cui === '0') {
                continue;
            }

            $record = [
                'id' => (string) Str::orderedUuid(),
                'cui' => $cui,
                'fiscal_year' => $year,
                'caen_code' => self::text($row['caen'] ?? ''),
                'source' => SourceName::MinisterulFinantelor->value,
                'raw_object_key' => $fetched->evidenceKey,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            foreach (self::FIELDS as $field => $label) {
                $value = isset($columns[$field]) ? ($row[$columns[$field]] ?? '') : '';
                $record[$field] = $field === 'employees' ? self::nonNegativeInt($value) : self::int($value);
            }

            $buffer[] = $record;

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

        CompanyFinancial::query()->upsert($rows, ['cui', 'fiscal_year'], [
            'caen_code', 'fixed_assets_lei', 'current_assets_lei', 'liabilities_lei', 'equity_lei',
            'turnover_lei', 'total_revenue_lei', 'total_expenses_lei', 'gross_profit_lei',
            'net_profit_lei', 'net_loss_lei', 'employees', 'raw_object_key', 'updated_at',
        ]);

        return count($rows);
    }

    /**
     * Read the segment's dictionary (its companion `.csv`) and resolve each of our columns to the `I` column
     * that holds it, by the Ministry's own label. The dictionary has no header — each line is `label;iN`.
     *
     * @return array<string, string>  our column => `I` column
     */
    private function fieldColumns(DatasetRef $dataset): array
    {
        $ref = $dataset->resource('web_uu_an', ['csv'])
            ?? throw new RuntimeException('The financial-statements dataset carries no WEB_UU_AN dictionary (.csv).');

        $fetched = $this->fetch->fetch($ref, 'mfinante');

        try {
            $labelToColumn = [];

            foreach (file($fetched->localPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $parts = explode($this->mfinante->delimiter === ',' ? ';' : $this->mfinante->delimiter, $line);

                if (count($parts) >= 2 && trim($parts[1]) !== '') {
                    $labelToColumn[self::norm($parts[0])] = strtolower(trim($parts[1]));
                }
            }
        } finally {
            $this->fetch->cleanup($fetched);
        }

        $columns = [];

        foreach (self::FIELDS as $field => $needle) {
            foreach ($labelToColumn as $label => $column) {
                if ($label === $needle || str_starts_with($label, $needle)) {
                    $columns[$field] = $column;
                    break;
                }
            }
        }

        return $columns;
    }

    /**
     * The WEB_UU_AN data file to import, with its year and dataset: the one for `$forYear`, or — when that is
     * null — the latest year on offer.
     *
     * @return array{0: ResourceRef, 1: int, 2: DatasetRef}|null
     */
    private function choose(?int $forYear): ?array
    {
        $file = null;
        $owner = null;
        $year = -1;

        foreach ($this->ckan->datasets($this->mfinante->datasetQuery) as $dataset) {
            $resource = $dataset->resource('web_uu_an', $this->mfinante->formatPreference);

            if ($resource === null) {
                continue;
            }

            $found = self::yearOf($dataset->title) ?? self::yearOf($resource->fileName);

            if ($found === null) {
                continue;
            }

            if ($forYear !== null) {
                if ($found === $forYear) {
                    return [$resource, $found, $dataset];
                }

                continue;
            }

            if ($found > $year) {
                $year = $found;
                $file = $resource;
                $owner = $dataset;
            }
        }

        return $file === null || $owner === null ? null : [$file, $year, $owner];
    }

    private static function yearOf(string $text): ?int
    {
        return preg_match('/(20\d{2})/', $text, $matches) === 1 ? (int) $matches[1] : null;
    }

    private static function norm(string $value): string
    {
        $value = mb_strtolower(trim($value));
        $value = strtr($value, ['ă' => 'a', 'â' => 'a', 'î' => 'i', 'ș' => 's', 'ş' => 's', 'ț' => 't', 'ţ' => 't']);

        return (string) preg_replace('/\s+/', ' ', $value);
    }

    private static function text(string $value): ?string
    {
        $value = trim($value);

        return $value === '' ? null : mb_substr($value, 0, 8);
    }

    private static function int(string $value): ?int
    {
        $value = trim($value);

        return $value !== '' && preg_match('/^-?\d+$/', $value) === 1 ? (int) $value : null;
    }

    private static function nonNegativeInt(string $value): ?int
    {
        $int = self::int($value);

        return $int !== null && $int >= 0 ? $int : null;
    }
}
