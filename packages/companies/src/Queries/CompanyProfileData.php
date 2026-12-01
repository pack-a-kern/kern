<?php

declare(strict_types=1);

namespace Kern\Companies\Queries;

use Illuminate\Database\Eloquent\Collection;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyFinancial;
use Kern\Companies\Models\CompanyProcurement;
use Kern\Companies\Models\CompanyProcurementStat;
use Kern\Companies\Models\CompanyTaxStatus;

/**
 * Everything a company page shows, gathered once (ADR 0032): the company, its live tax standing, its
 * procurement roll-up, how many court cases it has, and its most recent contracts.
 */
final readonly class CompanyProfileData
{
    /**
     * @param  list<string>  $authorizedCaen  every CAEN code the company is authorised for
     * @param  Collection<int, CompanyProcurement>  $recentContracts
     */
    public function __construct(
        public Company $company,
        public ?CompanyTaxStatus $taxStatus,
        public ?CompanyProcurementStat $procurement,
        public ?CompanyFinancial $financials,
        public array $authorizedCaen,
        public int $caseCount,
        public Collection $recentContracts,
    ) {
    }
}
