<?php

declare(strict_types=1);

namespace Kern\Companies\Queries;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Kern\Companies\Enums\CompanyStatus;
use Kern\Companies\Models\Company;
use Kern\Companies\Support\LegalForm;

/**
 * The other companies registered at a company's address: the same place and the same address text, as ONRC
 * writes it. ONRC's open data rarely gives the street number, so this is mostly the same street of the same
 * locality — read as such.
 *
 * Sole traders take no part, either way ({@see LegalForm}): their registered office is usually their home, and a
 * person's home is not listed beside others; nor does a company whose form is not known. An address that names no street (only a sector, say) has no neighbours worth naming.
 * The active come first, a page at a time; they are counted up to {@see self::COUNTED}, and paged no further.
 */
final class SameAddress
{
    /** How many a company's profile carries; the rest are asked a page at a time. */
    public const FIRST = 5;

    public const COUNTED = 1000;

    /** An address that starts with one of these holds no street. */
    private const NO_STREET = '/^\s*(sector|nr\.|bl\.|sc\.|et\.|ap\.)/i';

    /**
     * A page of them, and how many in all; null when the address is not one to look up.
     *
     * @return array{total: int, capped: bool, has_more: bool, companies: list<Company>}|null
     */
    public function page(Company $company, int $page, int $perPage): ?array
    {
        $address = $company->address === null ? '' : trim($company->address);

        if ($address === '' || $company->place_name_id === null || preg_match(self::NO_STREET, $address) === 1
            || LegalForm::isPersonal($company->legal_form)) {
            return null;
        }

        /** @var Builder<Company> $query */
        $query = Company::query()
            ->where('place_name_id', $company->place_name_id)
            ->where('address', $company->address)
            ->where('cui', '<>', $company->cui)
            // Only known forms of a legal person, compared as PHP compares them; anything else may be a home.
            ->whereIn(DB::raw('upper(trim(legal_form))'), LegalForm::CORPORATE);

        $total = DB::connection($company->getConnectionName())->query()
            ->fromSub($query->clone()->toBase()->select('cui')->limit(self::COUNTED + 1), 'same')
            ->count();

        $capped = $total > self::COUNTED;
        $total = min($total, self::COUNTED);
        $companies = $total === 0 ? [] : array_values($query
            ->orderByRaw('case when status = ? then 0 else 1 end', [CompanyStatus::Active->value])
            ->orderBy('name')
            ->orderBy('cui')
            ->forPage($page, $perPage)
            ->get()
            ->all());

        return [
            'total' => $total,
            'capped' => $capped,
            'has_more' => $page * $perPage < $total,
            'companies' => $companies,
        ];
    }
}
