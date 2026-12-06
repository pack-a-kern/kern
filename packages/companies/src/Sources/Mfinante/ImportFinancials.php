<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Mfinante;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Kern\Companies\Config\BulkSourceConfig;
use Kern\Companies\Config\DataGovConfig;
use Kern\Companies\Config\FinancialFile;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Ingestion\BulkUpsert;
use Kern\Companies\Ingestion\IngestionLedger;
use Kern\Companies\Ingestion\RunResult;
use Kern\Companies\Models\CompanyFinancial;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Reference\ReferenceData;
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
 * dataset that splits the filers by kind — micro and small companies (`WEB_UU_AN…`), large and medium ones
 * (`WEB_BL_BS_SL_AN…`), those reporting under IFRS (`WEB_IR_AN…`), non-profits, banks… Each kind is a pair: a
 * `.txt` of data headed `CUI,CAEN,I1…I20`, and a companion `.csv` *dictionary* that says what each `I` column
 * is (`Cifra de afaceri neta;i13`, …). Which kinds are read is configured ({@see FinancialFile}).
 *
 * The `I` columns are opaque and could be reordered between years, and each kind has its own dictionary, so
 * the mapping is **read from the dictionary at import time**, by matching the Ministry's Romanian label, not
 * hard-coded. The latest published year is taken unless one is named — the year whose dataset carries the
 * first configured kind. Each file is its own run (its own evidence, its own unchanged-skip); a kind the
 * year does not carry is simply not read. Figures are whole lei; a blank is null, never zero, and the net
 * result may be negative. Written per (company, year) — a company files as one kind in a year.
 */
final readonly class ImportFinancials
{
    /** The largest head count `ext_company_financials.employees` holds: Postgres's `integer`. */
    private const EMPLOYEES_MAX = 2_147_483_647;

    /**
     * Our columns, each found in the dictionary by the start of the Ministry's label (accent-insensitive) —
     * any of the spellings its dictionaries use (`Profit brut` for small companies, `Profitul brut` for large).
     */
    private const FIELDS = [
        'fixed_assets_lei' => ['active imobilizate'],
        'current_assets_lei' => ['active circulante'],
        'liabilities_lei' => ['datorii'],
        'equity_lei' => ['capitaluri'],
        'turnover_lei' => ['cifra de afaceri neta'],
        'total_revenue_lei' => ['venituri totale'],
        'total_expenses_lei' => ['cheltuieli totale'],
        'gross_profit_lei' => ['profit brut', 'profitul brut'],
        'net_profit_lei' => ['profit net', 'profitul net'],
        'net_loss_lei' => ['pierdere neta'],
        'employees' => ['numar mediu de salariati'],
    ];

    public function __construct(
        private CkanClient $ckan,
        private BulkFetch $fetch,
        private IngestionLedger $ledger,
        private BulkUpsert $writer,
        private DataGovConfig $dataGov,
        private BulkSourceConfig $mfinante,
        /** @var list<FinancialFile> */
        private array $files,
        private ReferenceData $references,
    ) {
    }

    /**
     * Import a financial year, one run per kind of filer. With no year the latest published one is taken;
     * pass a year to backfill it — each year is its own dataset, and the years accumulate (the write keys by
     * company and year).
     *
     * @return list<SourceRun>
     */
    public function import(?int $forYear = null): array
    {
        $this->references->require(SourceName::MinisterulFinantelor);

        $published = $this->published();
        $year = $forYear ?? array_key_last($published);

        if ($year === null || ! isset($published[$year])) {
            $this->ledger->refuse(SourceName::MinisterulFinantelor, $forYear === null
                ? "No financial-statements dataset with a {$this->files[0]->data} file found for '{$this->mfinante->datasetQuery}'."
                : "No financial-statements dataset for {$forYear} with a {$this->files[0]->data} file.");
        }

        return $this->importYear($published[$year], $year);
    }

    /**
     * Import every published year from `$fromYear` to the latest, oldest first — a backfill in one go. A year
     * already read is skipped file by file, as on any run, so starting earlier than needed costs a request a year.
     *
     * @return list<SourceRun>
     */
    public function importSince(int $fromYear): array
    {
        $this->references->require(SourceName::MinisterulFinantelor);

        $years = array_filter($this->published(), static fn (int $year): bool => $year >= $fromYear, ARRAY_FILTER_USE_KEY);

        if ($years === []) {
            $this->ledger->refuse(SourceName::MinisterulFinantelor, "No financial-statements dataset from {$fromYear} on with a {$this->files[0]->data} file.");
        }

        $runs = [];

        foreach ($years as $year => $dataset) {
            array_push($runs, ...$this->importYear($dataset, $year));
        }

        return $runs;
    }

    /** @return list<SourceRun> one per kind of filer the year carries */
    private function importYear(DatasetRef $dataset, int $year): array
    {
        $runs = [];

        foreach ($this->files as $kind) {
            $file = $dataset->resourceFor($kind->data, $year, $this->mfinante->formatPreference);

            if ($file !== null) {
                $runs[] = $this->ledger->capture(
                    SourceName::MinisterulFinantelor,
                    fn (): RunResult => $this->importFile($dataset, $kind, $file, $year),
                );
            }
        }

        return $runs;
    }

    private function importFile(DatasetRef $dataset, FinancialFile $kind, ResourceRef $file, int $year): RunResult
    {
        $last = $this->ledger->lastSuccessForResource(SourceName::MinisterulFinantelor, $file->resourceId);

        if (Freshness::unchanged($file, $last)) {
            return RunResult::skippedUnchanged($file);
        }

        $columns = $this->fieldColumns($dataset, $kind, $year);
        $fetched = $this->fetch->fetch($file, 'datagov/mfinante');

        try {
            $written = $this->load($fetched, $year, $columns);
        } finally {
            $this->fetch->cleanup($fetched);
        }

        return RunResult::wrote($written, $file, $fetched->evidenceKey);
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

            if ($cui === null) {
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
     * @param  list<array<string, scalar|null>>  $rows
     */
    private function flush(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        return $this->writer->write((new CompanyFinancial())->getTable(), $rows, ['cui', 'fiscal_year'], [
            'caen_code', 'fixed_assets_lei', 'current_assets_lei', 'liabilities_lei', 'equity_lei',
            'turnover_lei', 'total_revenue_lei', 'total_expenses_lei', 'gross_profit_lei',
            'net_profit_lei', 'net_loss_lei', 'employees', 'raw_object_key', 'updated_at',
        ]);
    }

    /**
     * Read the kind's dictionary (its companion `.csv`) and resolve each of our columns to the `I` column
     * that holds it, by the Ministry's own label. The dictionary has no header — each line is `label;iN`. A
     * dictionary that resolves no column at all is the wrong file, or a new layout: the import fails by name
     * rather than writing a year of blanks.
     *
     * @return array<string, string>  our column => `I` column
     */
    private function fieldColumns(DatasetRef $dataset, FinancialFile $kind, int $year): array
    {
        $ref = $dataset->resourceFor($kind->dictionary, $year, ['csv'])
            ?? throw new RuntimeException("The {$year} financial-statements dataset carries no {$kind->dictionary} dictionary (.csv).");

        $fetched = $this->fetch->fetch($ref, 'datagov/mfinante');

        try {
            $labelToColumn = [];

            foreach (file($fetched->localPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $parts = explode($this->mfinante->delimiter === ',' ? ';' : $this->mfinante->delimiter, $line);

                // A label written twice keeps its later column: 2014's and 2015's micro dictionaries name the gross
                // loss "Pierdere neta" too (i16), before the real net loss (i18) — the order is always gross profit,
                // gross loss, net profit, net loss.
                if (count($parts) >= 2 && trim($parts[1]) !== '') {
                    $labelToColumn[self::norm($parts[0])] = strtolower(trim($parts[1]));
                }
            }
        } finally {
            $this->fetch->cleanup($fetched);
        }

        $columns = [];

        foreach (self::FIELDS as $field => $needles) {
            foreach ($labelToColumn as $label => $column) {
                foreach ($needles as $needle) {
                    if (str_starts_with($label, $needle)) {
                        $columns[$field] = $column;
                        break 2;
                    }
                }
            }
        }

        if ($columns === []) {
            throw new RuntimeException("The {$kind->dictionary} dictionary names none of the expected indicators.");
        }

        return $columns;
    }

    /**
     * The published years, oldest first, each with its dataset: a year counts when its titled dataset carries
     * the first configured kind's file for that year. Of two datasets for one year (2024 and its "actualizat iunie
     * 2026"), the more recently updated.
     *
     * @return array<int, DatasetRef>
     */
    private function published(): array
    {
        $years = [];

        foreach ($this->ckan->datasets($this->mfinante->datasetQuery, $this->mfinante->publishers) as $dataset) {
            $year = $dataset->year();

            if ($year === null || $dataset->resourceFor($this->files[0]->data, $year, $this->mfinante->formatPreference) === null) {
                continue;
            }

            if (! isset($years[$year]) || (string) $dataset->lastModified > (string) $years[$year]->lastModified) {
                $years[$year] = $dataset;
            }
        }

        ksort($years);

        return $years;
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

    /** A whole number, or null: blank, not a number, or past what an integer holds — a mistyped figure, not one. */
    private static function int(string $value): ?int
    {
        $int = filter_var(trim($value), FILTER_VALIDATE_INT);

        return is_int($int) ? $int : null;
    }

    /**
     * A head count, or null when it cannot be one: negative, or past the column's own limit (a 32-bit integer) —
     * a 2022 filing gives 111 111 111 111 111 employees, which would otherwise stop the whole year's load.
     */
    private static function nonNegativeInt(string $value): ?int
    {
        $int = self::int($value);

        return $int !== null && $int >= 0 && $int <= self::EMPLOYEES_MAX ? $int : null;
    }
}
