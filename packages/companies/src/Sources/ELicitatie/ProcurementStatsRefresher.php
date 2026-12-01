<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\ELicitatie;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Kern\Companies\Models\CompanyProcurement;
use Kern\Companies\Models\CompanyProcurementStat;

/**
 * Recompute the per-company procurement roll-up (`ext_company_procurement_stats`) for a set of companies,
 * from the full procurement table, in one grouped query per chunk — never a query per company (ADR 0032).
 * Shared by every procurement importer so the roll-up is maintained one way, whatever the channel (the live
 * API or the open-data reports).
 */
final readonly class ProcurementStatsRefresher
{
    /**
     * @param  list<string>  $cuis  the supplier CUIs whose roll-up to recompute
     */
    public function refresh(array $cuis, int $chunk): void
    {
        if ($cuis === []) {
            return;
        }

        $now = Carbon::now()->toDateTimeString();

        foreach (array_chunk($cuis, max(1, $chunk)) as $group) {
            $aggregates = CompanyProcurement::query()
                ->whereIn('supplier_cui', $group)
                ->whereNotNull('supplier_cui')
                ->groupBy('supplier_cui')
                ->get([
                    DB::raw('supplier_cui as cui'),
                    DB::raw('count(*) as contracts_count'),
                    DB::raw('coalesce(sum(estimated_value_bani), 0) as total_value_bani'),
                    DB::raw('min(finalized_at) as first_finalized_at'),
                    DB::raw('max(finalized_at) as last_finalized_at'),
                ]);

            $rows = $aggregates->map(static fn (CompanyProcurement $stat): array => [
                'cui' => $stat->getAttribute('cui'),
                'contracts_count' => (int) $stat->getAttribute('contracts_count'),
                'total_value_bani' => (int) $stat->getAttribute('total_value_bani'),
                'first_finalized_at' => $stat->getAttribute('first_finalized_at'),
                'last_finalized_at' => $stat->getAttribute('last_finalized_at'),
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();

            if ($rows !== []) {
                CompanyProcurementStat::query()->upsert(
                    $rows,
                    ['cui'],
                    ['contracts_count', 'total_value_bani', 'first_finalized_at', 'last_finalized_at', 'updated_at'],
                );
            }
        }
    }
}
