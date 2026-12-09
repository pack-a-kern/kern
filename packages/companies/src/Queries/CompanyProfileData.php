<?php

declare(strict_types=1);

namespace Kern\Companies\Queries;

use Kern\Companies\Enums\CaenRevision;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyFinancial;
use Kern\Companies\Models\CompanyFormerRegistration;
use Kern\Companies\Models\CompanyProcurementStat;
use Kern\Companies\Models\CompanyTaxStatus;
use Kern\Companies\Models\TerritorialUnit;

/**
 * Everything a company page shows, gathered once (ADR 0032): the company, its live tax standing, its
 * procurement roll-up, how many court cases it has, and the most recent procurement it won.
 */
final readonly class CompanyProfileData
{
    /**
     * @param  list<array{code: string, revision: ?CaenRevision}>  $authorizedCaen  every activity the company is
     *     authorised for, with the CAEN edition it is in (null for an edition outside the record)
     * @param  array<string, string>  $caenLabels  "revision:code" → the nomenclature's label, for every code above
     *     and the principal one, where the nomenclature holds it
     * @param  list<array{code: int, label: string, main: bool}>  $states  every ONRC state the company holds — its
     *     states (`main`) first, then the mentions beside them
     * @param  list<ProcurementRecord>  $recentProcurement  contracts and direct acquisitions, newest first
     * @param  list<CompanyFormerRegistration>  $formerRegistrations  the registrations it held before, each with
     *     its standing, the most recently entered first
     * @param  array{total: int, capped: bool, has_more: bool, companies: list<Company>}|null  $sameAddress  the other companies at
     *     its address ({@see SameAddress}); null when its address is not one to look up
     */
    public function __construct(
        public Company $company,
        public array $states,
        public ?CompanyTaxStatus $taxStatus,
        public ?CompanyProcurementStat $procurement,
        /** @var list<CompanyFinancial> every year of accounts filed, oldest first */
        public array $financialYears,
        public array $authorizedCaen,
        public array $caenLabels,
        public ?TerritorialUnit $county,
        public ?TerritorialUnit $locality,
        public int $caseCount,
        public array $recentProcurement,
        public array $formerRegistrations,
        public ?array $sameAddress,
    ) {
    }
}
