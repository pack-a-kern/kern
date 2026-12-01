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
use Kern\Companies\Sources\DataGov\FetchedResource;
use Kern\Companies\Sources\DataGov\Freshness;
use Kern\Companies\Sources\DataGov\ResourceRef;
use Kern\Companies\Support\FiscalCode;
use RuntimeException;

/**
 * Load the yearly company accounts (bilanț) the Ministry of Finance publishes (ADR 0032). Each year is a
 * dataset; the figures for general companies are its `WEB_UU_AN…` file — comma-delimited text, headed
 * `CUI,CAEN,I1…I20`. The indicator columns are the Ministry's own structure (its data dictionary names
 * them), so the mapping lives here as the ANAF field paths do; only the dataset search is configured.
 *
 * The latest published year is taken, read from the dataset title. Figures are whole lei; a blank is null,
 * never zero, and the net result may be negative. Written per (company, year), streamed and batched.
 */
final readonly class ImportFinancials
{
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

            [$file, $year] = $chosen;
            $last = $this->ledger->lastSuccessForResource(SourceName::MinisterulFinantelor, $file->resourceId);

            if (Freshness::unchanged($file, $last)) {
                return RunResult::skippedUnchanged($file->resourceId, $file->lastModified);
            }

            $fetched = $this->fetch->fetch($file, 'mfinante');

            try {
                $written = $this->load($fetched, $year);
            } finally {
                $this->fetch->cleanup($fetched);
            }

            return RunResult::wrote($written, $file->sizeBytes, $file->resourceId, $file->lastModified, $fetched->evidenceKey);
        });
    }

    private function load(FetchedResource $fetched, int $year): int
    {
        $now = Carbon::now()->toDateTimeString();
        $buffer = [];
        $written = 0;

        foreach (TabularReader::rows($fetched->localPath, $fetched->ref->format, $this->mfinante->delimiter) as $row) {
            $cui = FiscalCode::normalize($row['cui'] ?? null);

            if ($cui === null || $cui === '0') {
                continue;
            }

            $buffer[] = [
                'id' => (string) Str::orderedUuid(),
                'cui' => $cui,
                'fiscal_year' => $year,
                'caen_code' => self::text($row['caen'] ?? ''),
                'fixed_assets_lei' => self::int($row['i1'] ?? ''),
                'current_assets_lei' => self::int($row['i2'] ?? ''),
                'liabilities_lei' => self::int($row['i7'] ?? ''),
                'equity_lei' => self::int($row['i10'] ?? ''),
                'turnover_lei' => self::int($row['i13'] ?? ''),
                'total_revenue_lei' => self::int($row['i14'] ?? ''),
                'total_expenses_lei' => self::int($row['i15'] ?? ''),
                'gross_profit_lei' => self::int($row['i16'] ?? ''),
                'net_profit_lei' => self::int($row['i18'] ?? ''),
                'net_loss_lei' => self::int($row['i19'] ?? ''),
                'employees' => self::nonNegativeInt($row['i20'] ?? ''),
                'source' => SourceName::MinisterulFinantelor->value,
                'raw_object_key' => $fetched->evidenceKey,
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

        CompanyFinancial::query()->upsert($rows, ['cui', 'fiscal_year'], [
            'caen_code', 'fixed_assets_lei', 'current_assets_lei', 'liabilities_lei', 'equity_lei',
            'turnover_lei', 'total_revenue_lei', 'total_expenses_lei', 'gross_profit_lei',
            'net_profit_lei', 'net_loss_lei', 'employees', 'raw_object_key', 'updated_at',
        ]);

        return count($rows);
    }

    /**
     * The WEB_UU_AN file to import, with its year: the one for `$forYear`, or — when that is null — the one
     * for the latest year on offer.
     *
     * @return array{0: ResourceRef, 1: int}|null
     */
    private function choose(?int $forYear): ?array
    {
        $file = null;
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
                    return [$resource, $found];
                }

                continue;
            }

            if ($found > $year) {
                $year = $found;
                $file = $resource;
            }
        }

        return $file === null ? null : [$file, $year];
    }

    private static function yearOf(string $text): ?int
    {
        return preg_match('/(20\d{2})/', $text, $matches) === 1 ? (int) $matches[1] : null;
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
