<?php

declare(strict_types=1);

namespace Kern\Companies\Http\Controllers;

use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Kern\Companies\Config\AnafConfig;
use Kern\Companies\Config\SearchConfig;
use Kern\Companies\Enums\CaenRevision;
use Kern\Companies\Http\ProcurementRecordJson;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyFinancial;
use Kern\Companies\Models\CompanyFormerRegistration;
use Kern\Companies\Models\CompanyTaxStatus;
use Kern\Companies\Queries\CompanyFilter;
use Kern\Companies\Queries\CompanyProfile;
use Kern\Companies\Queries\CompanyProfileData;
use Kern\Companies\Queries\CompanySearch;
use Kern\Companies\Sources\Anaf\RefreshTaxStatus;
use Kern\Companies\Support\FiscalCode;
use Kern\Companies\Support\InsolvencyRisk;
use Kern\Companies\Support\LegalForm;
use Throwable;

/**
 * Read a company by CUI, or search by name or CUI (optionally narrowed to a CAEN activity). Reads only the
 * record's own tables through the query classes; it never reaches a source. What it returns is shaped here,
 * so a column added to a table is not exposed by accident.
 */
final class CompanyController
{
    /** A search's page, unless it asks for another size (up to the configured most). */
    private const PER_PAGE = 10;

    public function __construct(
        private readonly CompanyProfile $profile,
        private readonly CompanySearch $search,
        private readonly SearchConfig $config,
        private readonly RefreshTaxStatus $taxStatus,
        private readonly AnafConfig $anaf,
    ) {
    }

    /**
     * One company in full by its CUI, with or without "RO": who it is, its standing, its yearly accounts, its
     * contracts. Opening one whose ANAF snapshot is missing or past its life checks it with ANAF first — waiting
     * briefly for its turn, and answering with what is held when that does not come or ANAF fails.
     */
    public function show(string $cui): JsonResponse
    {
        $normalized = FiscalCode::normalize($cui);

        // Only a company the record holds is opened, and only then is ANAF asked: a made-up CUI asks nothing of
        // ANAF and writes nothing.
        if ($normalized === null || ! Company::query()->whereKey($normalized)->exists()) {
            return new JsonResponse(['message' => 'No company with CUI ' . ($normalized ?? $cui) . '.'], 404);
        }

        $this->checkTaxStatus($normalized);
        $data = $this->profile->forCui($normalized);

        if ($data === null) {
            return new JsonResponse(['message' => "No company with CUI {$normalized}."], 404);
        }

        return new JsonResponse($this->profile($data));
    }

    /** The live ANAF check of a company being opened, when on and due; a failure leaves the held snapshot as it is. */
    private function checkTaxStatus(string $normalized): void
    {
        if (! $this->anaf->live || ! $this->taxStatus->isStale(CompanyTaxStatus::query()->find($normalized))) {
            return;
        }

        try {
            $this->taxStatus->refreshIfStale($normalized, $this->anaf->liveWaitSeconds);
        } catch (Throwable) {
            // ANAF down, or its turn not come: the page shows what is held; the background refresh tries again.
        }
    }

    /**
     * A search by name or CUI (`q`), by activity (`caen`, optionally `caen_revision`), by place (`county`,
     * `locality`: SIRUTA codes), or together, a page at a time (`page`, `per_page`; ten by
     * default). It names at least a term, an activity or a place. Malformed input is answered 422 before anything
     * reaches the database; a name term shorter than the configured minimum too, since a letter or two matches most
     * of the register and cannot use the name index. `meta.has_more` says whether a next page follows; how many
     * there are in all is not counted.
     */
    public function index(Request $request): JsonResponse
    {
        $input = $request->validate([
            // Printable text only: a control character (a NUL above all) or broken UTF-8 would reach the
            // database and fail there, a server error for a malformed request.
            'q' => ['nullable', 'string', "min:{$this->config->minTermLength}", 'max:200', 'regex:/^[^\p{Cc}]*$/u'],
            'caen' => ['nullable', 'string', 'regex:/^[0-9]{2,4}$/'],
            'caen_revision' => ['nullable', Rule::enum(CaenRevision::class)],
            'county' => ['nullable', 'integer', 'min:1'],
            'locality' => ['nullable', 'integer', 'min:1'],
            // Bounded: every page before it is read to reach it.
            'page' => ['nullable', 'integer', 'min:1', 'max:50'],
            'per_page' => ['nullable', 'integer', 'min:1', "max:{$this->config->maxResults}"],
        ]);

        $text = static fn (string $key): ?string => is_scalar($input[$key] ?? null) && trim((string) $input[$key]) !== '' ? trim((string) $input[$key]) : null;
        $number = static fn (string $key): ?int => is_numeric($input[$key] ?? null) ? (int) $input[$key] : null;
        $filter = new CompanyFilter(
            term: $text('q'),
            caen: $text('caen'),
            caenRevision: $text('caen_revision'),
            county: $number('county'),
            locality: $number('locality'),
        );

        if (! $filter->narrows()) {
            return new JsonResponse(['message' => 'Give a search term (q), a CAEN code (caen) or a place (county, locality).'], 422);
        }

        $page = $number('page') ?? 1;
        $perPage = $number('per_page') ?? self::PER_PAGE;
        $found = $this->search->page($filter, $page, $perPage);
        // Their places in one read, not one a company.
        $companies = (new EloquentCollection($found->companies))->load('place')->all();

        return new JsonResponse([
            'data' => array_map($this->summary(...), $companies),
            'meta' => ['page' => $page, 'per_page' => $perPage, 'has_more' => $found->hasMore],
        ]);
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
                // A sole trader's office is their home: not given out ({@see LegalForm}).
                'address' => LegalForm::isPersonal($data->company->legal_form) ? null : $data->company->address,
                'postal_code' => LegalForm::isPersonal($data->company->legal_form) ? null : $data->company->postal_code,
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
                // ANAF's word on whether the company is still registered (active, radiated…): what "active" means.
                'registration_status' => $data->taxStatus->registration_status,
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
            // The other companies registered at its address (rarely with a number: mostly its street), sole traders
            // left out; null when the address is not one to look up.
            'same_address' => $data->sameAddress === null ? null : [
                'total' => $data->sameAddress['total'],
                'capped' => $data->sameAddress['capped'],
                'has_more' => $data->sameAddress['has_more'],
                'data' => array_map(SameAddressController::row(...), $data->sameAddress['companies']),
            ],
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
     * @return array<string, mixed>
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
            // An estimate after Altman's Z'' model, from this year's figures; null where they do not allow one.
            'insolvency_risk' => InsolvencyRisk::of($year)?->toArray(),
        ];
    }
}
