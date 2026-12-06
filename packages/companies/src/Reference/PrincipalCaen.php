<?php

declare(strict_types=1);

namespace Kern\Companies\Reference;

use Kern\Companies\Enums\CaenRevision;
use Kern\Companies\Models\CaenCode;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyCaen;

/**
 * Which edition a company's principal CAEN code is in. ANAF gives the code bare ("6110", sometimes without its
 * leading zero: "150"), and the same number can mean different activities in Rev.2 and Rev.3. The company's own
 * ONRC list of authorised activities, which does say the edition, decides:
 *
 *  1. the code is in the list as Rev.3 → Rev.3; only as Rev.2 → Rev.2;
 *  2. not in the list → the nomenclature: a code only Rev.2 has is Rev.2; one Rev.3 has (alone or with Rev.2)
 *     is Rev.3, since ANAF answers with the code it has already moved the company to;
 *  3. a code no edition has → no edition, so no label is shown for it rather than a wrong one.
 *
 * Two queries for a whole batch: the companies' list entries for their codes, and the nomenclature for the codes.
 */
final readonly class PrincipalCaen
{
    /**
     * @param  array<string, string>  $codes  CUI => the code as ANAF gave it
     * @return array<string, array{code: string, revision: CaenRevision|null}>  CUI => the code, padded, and its edition
     */
    public function resolve(array $codes): array
    {
        $codes = array_map(self::pad(...), $codes);

        if ($codes === []) {
            return [];
        }

        $listed = $this->listed($codes);
        $known = $this->known(array_values(array_unique($codes)));
        $resolved = [];

        foreach ($codes as $cui => $code) {
            $resolved[$cui] = ['code' => $code, 'revision' => self::edition($listed[$cui] ?? [], $known[$code] ?? [])];
        }

        return $resolved;
    }

    /**
     * @param  array<string, true>  $listed  the editions the company's list holds the code in
     * @param  array<string, true>  $known  the editions the nomenclature has the code in
     */
    private static function edition(array $listed, array $known): ?CaenRevision
    {
        foreach ([$listed, $known] as $editions) {
            if (isset($editions[CaenRevision::Rev3->value])) {
                return CaenRevision::Rev3;
            }

            if (isset($editions[CaenRevision::Rev2->value])) {
                return CaenRevision::Rev2;
            }
        }

        return null;
    }

    /**
     * The editions each company's ONRC list holds its principal code in.
     *
     * @param  array<string, string>  $codes
     * @return array<string, array<string, true>>
     */
    private function listed(array $codes): array
    {
        $company = new Company();
        $list = new CompanyCaen();
        $rows = CompanyCaen::query()->toBase()
            ->join($company->getTable(), "{$company->getTable()}.reg_com", '=', "{$list->getTable()}.reg_com")
            ->whereIn("{$company->getTable()}.cui", array_map('strval', array_keys($codes)))
            ->whereIn("{$list->getTable()}.caen_code", array_values(array_unique($codes)))
            ->get(["{$company->getTable()}.cui", "{$list->getTable()}.caen_code", "{$list->getTable()}.caen_version"]);
        $listed = [];

        foreach ($rows as $row) {
            $revision = CaenRevision::fromDatagovVersion((string) $row->caen_version);

            if ($revision !== null && $codes[(string) $row->cui] === $row->caen_code) {
                $listed[(string) $row->cui][$revision->value] = true;
            }
        }

        return $listed;
    }

    /**
     * The editions the nomenclature has each code in, as a class.
     *
     * @param  list<string>  $codes
     * @return array<string, array<string, true>>
     */
    private function known(array $codes): array
    {
        $known = [];

        foreach (CaenCode::query()->toBase()->where('kind', 'class')->whereIn('code', $codes)->get(['code', 'revision']) as $row) {
            $known[(string) $row->code][(string) $row->revision] = true;
        }

        return $known;
    }

    /** ANAF drops a leading zero ("150" is 0150): a class code is four digits. */
    private static function pad(string $code): string
    {
        return ctype_digit($code) && strlen($code) < 4 ? str_pad($code, 4, '0', STR_PAD_LEFT) : $code;
    }
}
