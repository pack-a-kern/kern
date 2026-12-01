<?php

declare(strict_types=1);

namespace Kern\Companies\Queries;

use Kern\Companies\Config\SearchConfig;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyCaen;
use Kern\Companies\Models\CompanyCase;
use Kern\Companies\Models\CompanyFinancial;
use Kern\Companies\Models\CompanyProcurement;
use Kern\Companies\Models\CompanyProcurementStat;
use Kern\Companies\Models\CompanyTaxStatus;
use Kern\Companies\Support\FiscalCode;

/**
 * Assemble a company's profile (ADR 0032) with one query per part — the company, its tax snapshot, its
 * procurement roll-up (the small per-CUI row, not a scan of the millions), its case count and its latest
 * contracts — never a query per contract.
 */
final readonly class CompanyProfile
{
    public function __construct(private SearchConfig $config)
    {
    }

    public function forCui(string $cui): ?CompanyProfileData
    {
        $normalized = FiscalCode::normalize($cui);

        if ($normalized === null) {
            return null;
        }

        $company = Company::query()->where('cui', $normalized)->first();

        if ($company === null) {
            return null;
        }

        return new CompanyProfileData(
            company: $company,
            taxStatus: CompanyTaxStatus::query()->find($normalized),
            procurement: CompanyProcurementStat::query()->find($normalized),
            financials: CompanyFinancial::query()->where('cui', $normalized)->orderByDesc('fiscal_year')->first(),
            authorizedCaen: $company->reg_com === null ? [] : CompanyCaen::query()
                ->where('reg_com', $company->reg_com)
                ->orderBy('caen_code')
                ->pluck('caen_code')
                ->unique()
                ->values()
                ->all(),
            caseCount: CompanyCase::query()->where('cui', $normalized)->count(),
            recentContracts: CompanyProcurement::query()
                ->where('supplier_cui', $normalized)
                ->orderByDesc('finalized_at')
                ->limit($this->config->profileContracts)
                ->get(),
        );
    }
}
