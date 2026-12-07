<?php

declare(strict_types=1);

namespace Kern\Companies\Http\Controllers;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Kern\Companies\Config\SearchConfig;
use Kern\Companies\Enums\CaenRevision;
use Kern\Companies\Http\ProcurementRecordJson;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyFinancial;
use Kern\Companies\Models\CompanyFormerRegistration;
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
        private readonly SearchConfig $config,
    ) {
    }

    /** One company in full by its CUI, with or without "RO": who it is, its standing, its yearly accounts, its contracts. */
    public function show(string $cui): JsonResponse
    {
        $data = $this->profile->forCui($cui);

        if ($data === null) {
            return new JsonResponse(['message' => "No company with CUI {$cui}."], 404);
        }

        return new JsonResponse($this->profile($data));
    }

    /**
     * A search by name or CUI (`q`), by activity (`caen`, optionally `caen_revision`), or both. Malformed input
     * is answered 422 before anything reaches the database; a name term shorter than the configured minimum
     * too, since a letter or two matches most of the register and cannot use the name index.
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            // Printable text only: a control character (a NUL above all) or broken UTF-8 would reach the
            // database and fail there, a server error for a malformed request.
            'q' => ['nullable', 'string', "min:{$this->config->minTermLength}", 'regex:/^[^\p{Cc}]*$/u'],
            'caen' => ['nullable', 'string', 'regex:/^[0-9]{2,4}$/'],
            'caen_revision' => ['nullable', Rule::enum(CaenRevision::class)],
        ]);

        $term = trim((string) $request->query('q', ''));
        $caen = trim((string) $request->query('caen', ''));
        $revision = trim((string) $request->query('caen_revision', '')) ?: null;

        if ($term === '' && $caen === '') {
            return new JsonResponse(['message' => 'Give a search term (q) or a CAEN code (caen).'], 422);
        }

        // Their places in one read, not one a company.
        $companies = (new EloquentCollection($this->resolve($term, $caen, $revision)))->load('place')->all();

        return new JsonResponse(['data' => array_map($this->summary(...), $companies)]);
    }

    /**
     * @return list<Company>
     */
    private function resolve(string $term, string $caen, ?string $revision): array
    {
        if ($caen !== '') {
            return array_values($this->search->byCaen($caen, $revision, $term === '' ? null : $term)->all());
        }

        if (self::looksLikeCui($term)) {
            $company = $this->search->byCui($term);

            return $company === null ? [] : [$company];
        }

        return array_values($this->search->byName($term)->all());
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
                'states' => $data->states,
                'caen_label' => $data->company->caen_revision === null || $data->company->caen_code === null
                    ? null
                    : ($data->caenLabels[$data->company->caen_revision->value . ':' . $data->company->caen_code] ?? null),
                'county' => $data->county === null ? null : [
                    'siruta_code' => $data->county->siruta_code,
                    'name' => $data->county->name,
                    'plate' => $data->county->county_plate,
                    'region' => $data->county->region,
                ],
                'locality' => $data->locality === null ? null : [
                    'siruta_code' => $data->locality->siruta_code,
                    'name' => $data->locality->name,
                    'kind' => $data->locality->kind,
                    'latitude' => $data->locality->latitude,
                    'longitude' => $data->locality->longitude,
                ],
                'address' => $data->company->address,
                'postal_code' => $data->company->postal_code,
                'registered_at' => $data->company->registered_at?->toDateString(),
                'dissolved_at' => $data->company->dissolved_at?->toDateString(),
                'source' => $data->company->source,
            ],
            // Null: never checked. `found` false: checked, and ANAF does not know the CUI — then no fact is set.
            'tax_status' => $data->taxStatus === null ? null : [
                'found' => $data->taxStatus->found,
                'vat_payer' => $data->taxStatus->vat_payer,
                'vat_since' => $data->taxStatus->vat_since?->toDateString(),
                'cash_vat' => $data->taxStatus->cash_vat,
                'split_vat' => $data->taxStatus->split_vat,
                'inactive' => $data->taxStatus->inactive,
                'inactive_since' => $data->taxStatus->inactive_since?->toDateString(),
                'reactivated_at' => $data->taxStatus->reactivated_at?->toDateString(),
                'efactura' => $data->taxStatus->efactura,
                'efactura_since' => $data->taxStatus->efactura_since?->toDateString(),
                'checked_at' => $data->taxStatus->checked_at->toIso8601String(),
            ],
            'procurement' => $data->procurement === null ? null : [
                'contracts_count' => $data->procurement->contracts_count,
                'total_value_bani' => $data->procurement->total_value_bani,
                'first_finalized_at' => $data->procurement->first_finalized_at?->toDateString(),
                'last_finalized_at' => $data->procurement->last_finalized_at?->toDateString(),
            ],
            // The latest year on its own, and every year filed, oldest first.
            'financials' => $data->financialYears === [] ? null : self::financialYear($data->financialYears[array_key_last($data->financialYears)]),
            'financial_years' => array_map(self::financialYear(...), $data->financialYears),
            'authorized_caen' => array_map(static fn (array $activity): array => [
                'code' => $activity['code'],
                'revision' => $activity['revision']?->value,
                'label' => $activity['revision'] === null ? null : ($data->caenLabels[$activity['revision']->value . ':' . $activity['code']] ?? null),
            ], $data->authorizedCaen),
            'court_cases_count' => $data->caseCount,
            'recent_procurement' => array_map(ProcurementRecordJson::of(...), $data->recentProcurement),
            // What it was called and where, before the registration it lives under: ONRC gives when each began, not when it ended.
            'former_registrations' => array_map(static fn (CompanyFormerRegistration $former): array => [
                'reg_com' => $former->reg_com,
                'name' => $former->name,
                'legal_form' => $former->legal_form,
                'county_name' => $former->place?->county_name,
                'locality_name' => $former->place?->locality_name,
                'registered_at' => $former->registered_at?->toDateString(),
                'status' => $former->status?->value,
            ], $data->formerRegistrations),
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
            'status' => $company->status?->value,
            'missing_since' => $company->missing_since?->toIso8601String(),
            'caen_code' => $company->caen_code,
            'caen_revision' => $company->caen_revision?->value,
            'county_name' => $company->place?->county_name,
            'locality_name' => $company->place?->locality_name,
        ];
    }

    /**
     * One year of a company's accounts, in lei, as the Ministry published it.
     *
     * @return array<string, int|string|null>
     */
    private static function financialYear(CompanyFinancial $year): array
    {
        return [
            'fiscal_year' => $year->fiscal_year,
            'caen_code' => $year->caen_code,
            'turnover_lei' => $year->turnover_lei,
            'total_revenue_lei' => $year->total_revenue_lei,
            'total_expenses_lei' => $year->total_expenses_lei,
            'gross_profit_lei' => $year->gross_profit_lei,
            'net_profit_lei' => $year->net_profit_lei,
            'net_loss_lei' => $year->net_loss_lei,
            'fixed_assets_lei' => $year->fixed_assets_lei,
            'current_assets_lei' => $year->current_assets_lei,
            'liabilities_lei' => $year->liabilities_lei,
            'equity_lei' => $year->equity_lei,
            'employees' => $year->employees,
        ];
    }
}
