<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Onrc;

use Illuminate\Database\Connection;
use Kern\Companies\Enums\CompanyStatus;
use Kern\Companies\Models\CompanyState;
use Kern\Companies\Models\CompanyStateCode;
use Kern\Companies\Models\CompanyTaxStatus;

/**
 * A company's standing, worked out in SQL — what {@see \Kern\Companies\Ingestion\CompanyStandings} stores on the
 * company (`ext_companies.status`), and what an import reads of rows not yet stored. Of its ONRC *states* (not
 * the mentions beside them) the most severe ({@see CompanyStatus::mostSevereFirst()}); for a company with no
 * ONRC state, what ANAF said (`ext_company_tax_status.registration_status`); else unknown. Each lookup is off
 * a key — the states' (reg_com, code), the tax snapshot's CUI — so a page of companies costs a page of
 * lookups. For many companies at once — a whole register, an import's new firms — {@see joined()} reads every
 * standing in one grouped pass over the states instead. Plain SQL on Postgres and SQLite alike.
 */
final class CompanyStanding
{
    /**
     * The standing of the company whose columns are `$regCom` and `$cui` (qualified, as the outer query names
     * them), as a scalar SQL expression. Built only from quoted identifiers and the statuses' own values — no
     * input reaches it — so it is safe to place in raw SQL.
     *
     * @return literal-string
     */
    public static function of(Connection $connection, string $regCom, string $cui): string
    {
        $grammar = $connection->getQueryGrammar();
        $codes = $grammar->wrapTable((new CompanyStateCode())->getTable());
        $states = $grammar->wrapTable((new CompanyState())->getTable());
        $taxes = $grammar->wrapTable((new CompanyTaxStatus())->getTable());

        // Its tables' names are its own (`standing_…`): pasted into an outer query, a short one (`s`) would take
        // the place of the outer table of that name, and the outer column it is given would no longer resolve.
        $fromStates = 'select ' . self::severest('standing_state.status') . ' '
            . "from {$codes} standing_code join {$states} standing_state on standing_state.code = standing_code.code "
            . "where standing_code.reg_com = {$regCom} and standing_state.main";
        $fromAnaf = "select standing_tax.registration_status from {$taxes} standing_tax where standing_tax.cui = {$cui}";

        $unknown = CompanyStatus::Unknown->value;

        /** @var literal-string $sql */
        $sql = "coalesce(({$fromStates}), ({$fromAnaf}), '{$unknown}')";

        return $sql;
    }

    /**
     * The same standing for every row of a query at once: joins to add to its `from`, and the expression they make
     * of the row's `$regCom` and `$cui`. The states are read once, grouped by registration number, and joined, as
     * is ANAF's snapshot — a pass over each table, where {@see of()} looks each company up on its own. For a whole
     * register or an import's new firms; {@see of()} for a page or a handful.
     *
     * @return array{0: literal-string, 1: literal-string}
     */
    public static function joined(Connection $connection, string $regCom, string $cui): array
    {
        $grammar = $connection->getQueryGrammar();
        $codes = $grammar->wrapTable((new CompanyStateCode())->getTable());
        $states = $grammar->wrapTable((new CompanyState())->getTable());
        $taxes = $grammar->wrapTable((new CompanyTaxStatus())->getTable());
        $unknown = CompanyStatus::Unknown->value;

        $byRegister = 'select standing_code.reg_com, ' . self::severest('standing_state.status') . ' as status '
            . "from {$codes} standing_code join {$states} standing_state on standing_state.code = standing_code.code "
            . 'where standing_state.main group by standing_code.reg_com';

        /** @var literal-string $joins */
        $joins = "left join ({$byRegister}) standing_registered on standing_registered.reg_com = {$regCom} left join {$taxes} standing_tax on standing_tax.cui = {$cui}";
        /** @var literal-string $standing */
        $standing = "coalesce(standing_registered.status, standing_tax.registration_status, '{$unknown}')";

        return [$joins, $standing];
    }

    /** The most severe of the states in `$status`, an aggregate over a company's states ({@see CompanyStatus::mostSevereFirst()}). */
    private static function severest(string $status): string
    {
        $rank = [];
        $standing = [];

        foreach (CompanyStatus::mostSevereFirst() as $severity => $value) {
            $rank[] = "when '{$value->value}' then {$severity}";
            $standing[] = "when {$severity} then '{$value->value}'";
        }

        return "case min(case {$status} " . implode(' ', $rank) . ' end) ' . implode(' ', $standing) . ' end';
    }

    /**
     * Whether the company is struck out — by ONRC's states, or by ANAF for one ONRC does not list — as SQL.
     *
     * @return literal-string
     */
    public static function radiated(Connection $connection, string $regCom, string $cui): string
    {
        return self::of($connection, $regCom, $cui) . " = '" . CompanyStatus::Radiated->value . "'";
    }
}
