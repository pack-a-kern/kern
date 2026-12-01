<?php

declare(strict_types=1);

namespace Kern\Companies\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyProcurement;
use Kern\Companies\Queries\CompanyProfile;
use Kern\Companies\Queries\CompanyProfileData;
use Kern\Companies\Queries\CompanySearch;
use Kern\Companies\Support\FiscalCode;

/**
 * Read a company by CUI, or search by name or CUI (optionally narrowed to a CAEN activity). Reads only the
 * record's own tables through the query classes; it never reaches a source. What it returns is shaped here,
 * so a column added to a table is not exposed by accident.
 */
final class CompanyController
{
    public function __construct(
        private readonly CompanyProfile $profile,
        private readonly CompanySearch $search,
    ) {
    }

    public function show(string $cui): JsonResponse
    {
        $data = $this->profile->forCui($cui);

        if ($data === null) {
            return new JsonResponse(['message' => "No company with CUI {$cui}."], 404);
        }

        return new JsonResponse($this->profile($data));
    }

    public function index(Request $request): JsonResponse
    {
        $term = trim((string) $request->query('q', ''));
        $caen = trim((string) $request->query('caen', ''));
        $revision = trim((string) $request->query('caen_revision', '')) ?: null;

        if ($term === '' && $caen === '') {
            return new JsonResponse(['message' => 'Give a search term (q) or a CAEN code (caen).'], 422);
        }

        $companies = $this->resolve($term, $caen, $revision);

        return new JsonResponse(['data' => array_map($this->summary(...), $companies)]);
    }

    /**
     * @return list<Company>
     */
    private function resolve(string $term, string $caen, ?string $revision): array
    {
        if ($caen !== '') {
            return $this->search->byCaen($caen, $revision, $term === '' ? null : $term)->all();
        }

        if (self::looksLikeCui($term)) {
            $company = $this->search->byCui($term);

            return $company === null ? [] : [$company];
        }

        return $this->search->byName($term)->all();
    }

    private static function looksLikeCui(string $term): bool
    {
        return preg_match('/\p{L}/u', str_ireplace('RO', '', $term)) !== 1
            && FiscalCode::normalize($term) !== null;
    }

    /**
     * @return array<string, mixed>
     */
    private function profile(CompanyProfileData $data): array
    {
        return [
            'company' => $this->summary($data->company) + [
                'address' => $data->company->address,
                'postal_code' => $data->company->postal_code,
                'registered_at' => $data->company->registered_at?->toDateString(),
                'dissolved_at' => $data->company->dissolved_at?->toDateString(),
                'status_as_of' => $data->company->status_as_of?->toIso8601String(),
                'source' => $data->company->source,
            ],
            'tax_status' => $data->taxStatus === null ? null : [
                'vat_payer' => $data->taxStatus->vat_payer,
                'vat_since' => $data->taxStatus->vat_since?->toDateString(),
                'cash_vat' => $data->taxStatus->cash_vat,
                'split_vat' => $data->taxStatus->split_vat,
                'inactive' => $data->taxStatus->inactive,
                'efactura' => $data->taxStatus->efactura,
                'checked_at' => $data->taxStatus->checked_at?->toIso8601String(),
            ],
            'procurement' => $data->procurement === null ? null : [
                'contracts_count' => $data->procurement->contracts_count,
                'total_value_bani' => $data->procurement->total_value_bani,
                'first_finalized_at' => $data->procurement->first_finalized_at?->toDateString(),
                'last_finalized_at' => $data->procurement->last_finalized_at?->toDateString(),
            ],
            'financials' => $data->financials === null ? null : [
                'fiscal_year' => $data->financials->fiscal_year,
                'turnover_lei' => $data->financials->turnover_lei,
                'net_profit_lei' => $data->financials->net_profit_lei,
                'net_loss_lei' => $data->financials->net_loss_lei,
                'employees' => $data->financials->employees,
            ],
            'authorized_caen' => $data->authorizedCaen,
            'court_cases_count' => $data->caseCount,
            'recent_contracts' => $data->recentContracts->map(static fn (CompanyProcurement $c): array => [
                'object_name' => $c->object_name,
                'authority_name' => $c->authority_name,
                'closing_value_bani' => $c->closing_value_bani,
                'finalized_at' => $c->finalized_at?->toDateString(),
            ])->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(Company $company): array
    {
        return [
            'cui' => $company->cui,
            'name' => $company->name,
            'reg_com' => $company->reg_com,
            'legal_form' => $company->legal_form,
            'status' => $company->status->value,
            'status_label' => $company->status_label,
            'caen_code' => $company->caen_code,
            'caen_revision' => $company->caen_revision?->value,
            'county_name' => $company->county_name,
            'locality_name' => $company->locality_name,
        ];
    }
}
