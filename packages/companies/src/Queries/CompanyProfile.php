<?php

declare(strict_types=1);

namespace Kern\Companies\Queries;

use Kern\Companies\Config\SearchConfig;
use Kern\Companies\Enums\CaenRevision;
use Kern\Companies\Models\CaenCode;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyCaen;
use Kern\Companies\Models\CompanyCase;
use Kern\Companies\Models\CompanyFinancial;
use Kern\Companies\Models\CompanyFormerRegistration;
use Kern\Companies\Models\CompanyProcurementStat;
use Kern\Companies\Models\CompanyState;
use Kern\Companies\Models\CompanyStateCode;
use Kern\Companies\Models\CompanyTaxStatus;
use Kern\Companies\Support\FiscalCode;
use Kern\Companies\Support\Value;

/**
 * Assemble a company's profile (ADR 0032) with one query per part — the company, its tax snapshot, its
 * procurement roll-up (the small per-CUI row, not a scan of the millions), its latest accounts, its authorised
 * activities, the labels of every CAEN code shown, its county and locality, its case count, its latest
 * contracts and its former registrations — a fixed number of queries whatever the company, never one per code or per contract.
 */
final readonly class CompanyProfile
{
    public function __construct(private SearchConfig $config, private ProcurementRecords $procurement, private SameAddress $sameAddress)
    {
    }

    public function forCui(string $cui): ?CompanyProfileData
    {
        $normalized = FiscalCode::normalize($cui);

        if ($normalized === null) {
            return null;
        }

        $company = Company::query()->with('place.county', 'place.locality')->where('cui', $normalized)->first();

        if ($company === null) {
            return null;
        }

        $authorized = $this->authorizedCaen($company);
        return new CompanyProfileData(
            company: $company,
            states: $this->states($company),
            taxStatus: CompanyTaxStatus::query()->find($normalized),
            procurement: CompanyProcurementStat::query()->find($normalized),
            financialYears: array_values(CompanyFinancial::query()->where('cui', $normalized)->orderBy('fiscal_year')->get()->all()),
            authorizedCaen: $authorized,
            caenLabels: $this->caenLabels($company, $authorized),
            county: $company->place?->county,
            locality: $company->place?->locality,
            caseCount: CompanyCase::query()->where('cui', $normalized)->count(),
            recentProcurement: $this->procurement->page(new ProcurementFilter(supplier: $normalized), 1, $this->config->profileContracts)->records,
            formerRegistrations: array_values(CompanyFormerRegistration::query()->withStatus()->with('place')->where('cui', $normalized)
                ->orderByDesc('registered_at')->get()->all()),
            sameAddress: $this->sameAddress->page($company, 1, SameAddress::FIRST),
        );
    }

    /**
     * Every ONRC state the company holds, with ONRC's phrase — its states first, then the mentions. One query,
     * off the key (reg_com, code). A code the decoder does not (yet) hold is still listed, by its number.
     *
     * @return list<array{code: int, label: string, main: bool}>
     */
    private function states(Company $company): array
    {
        if ($company->reg_com === null) {
            return [];
        }

        $codes = (new CompanyStateCode())->getTable();
        $states = (new CompanyState())->getTable();

        return array_values(CompanyStateCode::query()
            ->leftJoin($states, "{$states}.code", '=', "{$codes}.code")
            ->where("{$codes}.reg_com", $company->reg_com)
            ->orderByDesc("{$states}.main")
            ->orderBy("{$codes}.code")
            ->get(["{$codes}.code", "{$states}.label", "{$states}.main"])
            ->map(static fn (CompanyStateCode $row): array => [
                'code' => (int) $row->code,
                'label' => Value::text($row->getAttribute('label') ?? $row->code),
                'main' => (bool) $row->getAttribute('main'),
            ])
            ->all());
    }

    /**
     * Every activity the company is authorised for, each once, with its CAEN edition. Read off the unique key
     * (reg_com, caen_code, caen_version), which leads with the registration number.
     *
     * @return list<array{code: string, revision: ?CaenRevision}>
     */
    private function authorizedCaen(Company $company): array
    {
        if ($company->reg_com === null) {
            return [];
        }

        return array_values(CompanyCaen::query()
            ->where('reg_com', $company->reg_com)
            ->orderBy('caen_code')
            ->orderBy('caen_version')
            ->get(['caen_code', 'caen_version'])
            ->map(static fn (CompanyCaen $row): array => [
                'code' => $row->caen_code,
                'revision' => CaenRevision::fromDatagovVersion($row->caen_version),
            ])
            ->unique(static fn (array $activity): string => $activity['code'] . ':' . ($activity['revision']->value ?? ''))
            ->all());
    }

    /**
     * The nomenclature's label for every code the profile shows — the principal activity and each authorised
     * one — in one read, keyed "revision:code". A code the nomenclature does not hold has no entry.
     *
     * @param  list<array{code: string, revision: ?CaenRevision}>  $authorized
     * @return array<string, string>
     */
    private function caenLabels(Company $company, array $authorized): array
    {
        $wanted = [];

        if ($company->caen_code !== null && $company->caen_revision !== null) {
            $wanted[$company->caen_revision->value . ':' . $company->caen_code] = true;
        }

        foreach ($authorized as $activity) {
            if ($activity['revision'] !== null) {
                $wanted[$activity['revision']->value . ':' . $activity['code']] = true;
            }
        }

        if ($wanted === []) {
            return [];
        }

        $codes = array_values(array_unique(array_map(static fn (string $key): string => explode(':', $key, 2)[1], array_keys($wanted))));

        $labels = [];

        foreach (CaenCode::query()->whereIn('code', $codes)->get(['revision', 'code', 'label']) as $code) {
            $key = $code->revision->value . ':' . $code->code;

            if (isset($wanted[$key])) {
                $labels[$key] = $code->label;
            }
        }

        return $labels;
    }
}
