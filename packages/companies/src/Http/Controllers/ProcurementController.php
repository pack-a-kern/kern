<?php

declare(strict_types=1);

namespace Kern\Companies\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Kern\Companies\Config\SearchConfig;
use Kern\Companies\Http\ProcurementRecordJson;
use Kern\Companies\Queries\ProcurementFilter;
use Kern\Companies\Queries\ProcurementRecord;
use Kern\Companies\Queries\ProcurementRecords;
use Kern\Companies\Support\FiscalCode;

/**
 * Public procurement, read any way the filter allows ({@see ProcurementFilter}): the records a page at a time,
 * their totals, the authorities, suppliers, CPV codes or localities with the most, and one record in full.
 * Malformed input is answered 422 before anything reaches the database; page sizes and top lengths are capped
 * at the configured maximum.
 *
 * Filters, all optional: `supplier`, `authority` (CUI), `cpv` (39294100-0), `county`, `locality` (SIRUTA
 * codes) with `side` (authority, supplier, either), `kind` (contract, direct_acquisition), `q` (in the title),
 * `from`, `to` (YYYY-MM-DD), `min_value`, `max_value` (lei).
 */
final class ProcurementController
{
    public function __construct(
        private readonly ProcurementRecords $records,
        private readonly SearchConfig $config,
    ) {
    }

    /** The records, newest first, a page at a time (`page`, `per_page`). */
    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', "max:{$this->config->maxResults}"],
        ]);
        $page = (int) ($input['page'] ?? 1);
        $perPage = (int) ($input['per_page'] ?? $this->config->profileContracts);
        $found = $this->records->page($this->filter($request), $page, $perPage);

        return new JsonResponse([
            'total' => $found->total,
            'page' => $page,
            'per_page' => $perPage,
            'data' => array_map(ProcurementRecordJson::of(...), $found->records),
        ]);
    }

    /** How many records and for how much, by year and by month, and how many authorities and suppliers. */
    public function summary(Request $request): JsonResponse
    {
        $summary = $this->records->summary($this->filter($request));

        return new JsonResponse([
            'total' => $summary->total,
            'total_value_bani' => $summary->valueBani,
            'authorities' => $summary->authorities,
            'suppliers' => $summary->suppliers,
            'years' => $summary->years,
            'months' => $summary->months,
        ]);
    }

    /** The authorities, suppliers, CPV codes or localities with the most, by value (`limit`). */
    public function top(Request $request, string $by): JsonResponse
    {
        $input = $request->validate(['limit' => ['nullable', 'integer', 'min:1', "max:{$this->config->maxResults}"]]);
        $top = $this->records->top($this->filter($request), $by, (int) ($input['limit'] ?? $this->config->profileContracts));

        return new JsonResponse(['data' => array_map(ProcurementRecordJson::top(...), $top)]);
    }

    /** One record in full, by kind and id. */
    public function show(string $kind, int $id): JsonResponse
    {
        $detail = $this->records->find($kind, $id);

        if ($detail === null) {
            return new JsonResponse(['message' => "No {$kind} {$id}."], 404);
        }

        return new JsonResponse(ProcurementRecordJson::detail($detail));
    }

    private function filter(Request $request): ProcurementFilter
    {
        $cui = ['nullable', 'string', 'regex:/^(?:[Rr][Oo])?[0-9]{1,10}$/'];
        $input = $request->validate([
            'supplier' => $cui,
            'authority' => $cui,
            'cpv' => ['nullable', 'string', 'regex:/^[0-9]{8}-[0-9]$/'],
            'county' => ['nullable', 'integer', 'min:1'],
            'locality' => ['nullable', 'integer', 'min:1'],
            'side' => ['nullable', Rule::in([ProcurementFilter::SIDE_AUTHORITY, ProcurementFilter::SIDE_SUPPLIER, ProcurementFilter::SIDE_EITHER])],
            'kind' => ['nullable', Rule::in([ProcurementRecord::CONTRACT, ProcurementRecord::DIRECT_ACQUISITION])],
            'q' => ['nullable', 'string', "min:{$this->config->minTermLength}", 'max:200'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'min_value' => ['nullable', 'numeric', 'min:0'],
            'max_value' => ['nullable', 'numeric', 'min:0'],
        ]);
        $bani = static fn (string $key): ?int => isset($input[$key]) ? (int) round((float) $input[$key] * 100) : null;
        $int = static fn (string $key): ?int => isset($input[$key]) ? (int) $input[$key] : null;
        $text = static fn (string $key): ?string => isset($input[$key]) && is_string($input[$key]) ? $input[$key] : null;

        return new ProcurementFilter(
            supplier: FiscalCode::normalize($text('supplier')),
            authority: FiscalCode::normalize($text('authority')),
            cpv: $text('cpv'),
            county: $int('county'),
            locality: $int('locality'),
            side: $text('side') ?? ProcurementFilter::SIDE_EITHER,
            kind: $text('kind'),
            text: $text('q'),
            from: $text('from'),
            to: $text('to'),
            minBani: $bani('min_value'),
            maxBani: $bani('max_value'),
        );
    }
}
