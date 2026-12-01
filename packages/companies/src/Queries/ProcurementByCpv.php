<?php

declare(strict_types=1);

namespace Kern\Companies\Queries;

use Illuminate\Database\Eloquent\Collection;
use Kern\Companies\Config\SearchConfig;
use Kern\Companies\Models\CompanyProcurement;

/**
 * Public procurement for one CPV code (ADR 0032) — the view a category page shows: how many contracts, their
 * total value, and the most recent of them with their authority, winner and value. Reads the `cpv_code`
 * index, newest-first, capped; the totals are one aggregate query, not a scan into PHP.
 */
final readonly class ProcurementByCpv
{
    public function __construct(private SearchConfig $config)
    {
    }

    public function forCpv(string $cpv, ?int $limit = null): ProcurementByCpvData
    {
        $cpv = trim($cpv);

        if ($cpv === '') {
            return new ProcurementByCpvData('', 0, 0, new Collection());
        }

        $limit = max(1, min($limit ?? $this->config->maxResults, $this->config->maxResults));
        $base = CompanyProcurement::query()->where('cpv_code', $cpv);

        return new ProcurementByCpvData(
            cpvCode: $cpv,
            contractsCount: (clone $base)->count(),
            totalValueBani: (int) (clone $base)->sum('estimated_value_bani'),
            records: (clone $base)->orderByDesc('finalized_at')->orderBy('id')->limit($limit)->get(),
        );
    }
}
