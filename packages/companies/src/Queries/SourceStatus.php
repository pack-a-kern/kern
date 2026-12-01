<?php

declare(strict_types=1);

namespace Kern\Companies\Queries;

use Kern\Companies\Enums\SourceName;
use Kern\Companies\Ingestion\IngestionLedger;
use Kern\Companies\Models\CaenCode;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyCaen;
use Kern\Companies\Models\CompanyCase;
use Kern\Companies\Models\CompanyFinancial;
use Kern\Companies\Models\CompanyProcurement;
use Kern\Companies\Models\CompanyTaxStatus;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Models\TerritorialUnit;

/**
 * The state of the record for an operator to see (ADR 0032): for each source that has run, its latest
 * attempt and its latest success — when, what standing, how much it wrote, which published file and where
 * that file is kept as evidence — and the current size of each table. Read from the run ledger and simple
 * counts, so it is cheap to call from an admin screen or a status endpoint.
 */
final readonly class SourceStatus
{
    public function __construct(private IngestionLedger $ledger)
    {
    }

    /**
     * @return array{sources: list<array<string, mixed>>, tables: array<string, int>}
     */
    public function overview(): array
    {
        $sources = [];

        foreach (SourceRun::query()->select('source')->distinct()->orderBy('source')->pluck('source') as $value) {
            $latest = SourceRun::query()->where('source', $value)->orderByDesc('started_at')->first();
            $success = $this->ledger->lastSuccess(SourceName::from($value));

            $sources[] = [
                'source' => $value,
                'last_status' => $latest?->status->value,
                'last_run_at' => ($latest?->finished_at ?? $latest?->started_at)?->toIso8601String(),
                'last_success_at' => $success?->finished_at?->toIso8601String(),
                'rows_last_success' => $success?->rows_written,
                'resource_id' => $success?->resource_id,
                'resource_modified_at' => $success?->resource_modified_at?->toIso8601String(),
                'evidence_key' => $success?->evidence_key,
                'message' => $latest?->message,
            ];
        }

        return ['sources' => $sources, 'tables' => $this->counts()];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function history(SourceName $source, int $limit): array
    {
        return SourceRun::query()
            ->where('source', $source->value)
            ->orderByDesc('started_at')
            ->limit($limit)
            ->get()
            ->map(static fn (SourceRun $run): array => [
                'status' => $run->status->value,
                'started_at' => $run->started_at->toIso8601String(),
                'finished_at' => $run->finished_at?->toIso8601String(),
                'rows_written' => $run->rows_written,
                'bytes' => $run->bytes,
                'resource_id' => $run->resource_id,
                'resource_modified_at' => $run->resource_modified_at?->toIso8601String(),
                'evidence_key' => $run->evidence_key,
                'message' => $run->message,
            ])
            ->all();
    }

    /**
     * @return array<string, int>
     */
    private function counts(): array
    {
        return [
            'companies' => Company::query()->count(),
            'caen_codes' => CaenCode::query()->count(),
            'territorial_units' => TerritorialUnit::query()->count(),
            'court_cases' => CompanyCase::query()->count(),
            'procurement' => CompanyProcurement::query()->count(),
            'tax_status' => CompanyTaxStatus::query()->count(),
            'financials' => CompanyFinancial::query()->count(),
            'authorized_caen' => CompanyCaen::query()->count(),
        ];
    }
}
