<?php

declare(strict_types=1);

namespace Kern\Companies\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Kern\Companies\Models\CompanyProcurement;
use Kern\Companies\Queries\ProcurementByCpv;

/**
 * Read public procurement by CPV code — the category view: the count and total value for a CPV, with its
 * most recent contracts (authority, winner, value, date). Reads only the record's own table through the
 * query class; what it returns is shaped here.
 */
final class ProcurementController
{
    public function __construct(private readonly ProcurementByCpv $byCpv)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $cpv = trim((string) $request->query('cpv', ''));

        if ($cpv === '') {
            return new JsonResponse(['message' => 'Give a CPV code (cpv), e.g. 39294100-0.'], 422);
        }

        $data = $this->byCpv->forCpv($cpv);

        return new JsonResponse([
            'cpv_code' => $data->cpvCode,
            'contracts_count' => $data->contractsCount,
            'total_value_bani' => $data->totalValueBani,
            'records' => $data->records->map(static fn (CompanyProcurement $c): array => [
                'kind' => $c->kind->value,
                'object_name' => $c->object_name,
                'cpv_label' => $c->cpv_label,
                'authority_cui' => $c->authority_cui,
                'authority_name' => $c->authority_name,
                'supplier_cui' => $c->supplier_cui,
                'supplier_name' => $c->supplier_name,
                'value_bani' => $c->closing_value_bani ?? $c->estimated_value_bani,
                'finalized_at' => $c->finalized_at?->toDateString(),
            ])->all(),
        ]);
    }
}
