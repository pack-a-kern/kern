<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Seap;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use Kern\Companies\Models\PlaceName;
use Kern\Companies\Models\SeapContract;
use Kern\Companies\Models\SeapDirectAcquisition;
use Kern\Companies\Models\SeapParty;
use Kern\Companies\Queries\RolledUp;

/**
 * Works out `ext_seap_rollup` again, whole, from the records as they stand (ADR 0032): the totals and rankings the
 * public pages ask of the whole country and of a place, so each is read off a few rows instead of every record.
 * After a procurement import, when the records changed, and after the places of parties are known.
 *
 * What it holds, and only that — a question outside it is answered from the records, as before
 * ({@see RolledUp}):
 *
 *  - everywhere: the total and its months; the authorities, suppliers, CPV codes and localities, ranked;
 *  - a locality, either side: its total and months, and its CPV codes ranked;
 *  - a locality's authorities, and its suppliers, ranked;
 *  - a county's localities (where the authority is), ranked.
 *
 * Each over two periods: all time, and the twelve months to the day it was built ({@see PERIOD_YEAR}).
 *
 * The same rules as reading the records live, so the two answer alike: a record is counted once and its value
 * summed once, but a supplier ranks by every contract it won, jointly or not; a replaced acquisition is left out
 * (its correction counts), a suspect value is not summed; a record without a day counts in a total, in no month.
 */
final readonly class ProcurementRollup
{
    public const TABLE = 'ext_seap_rollup';

    public const PERIODS_TABLE = 'ext_seap_rollup_periods';

    public const PERIOD_ALL = 'all_time';

    public const PERIOD_YEAR = 'last_12_months';

    /** The working tables, for this connection only and gone with it. */
    private const LINES = 'rollup_lines';

    private const PLACED = 'rollup_placed';

    public function __construct(private DatabaseManager $db)
    {
    }

    public function rebuild(): void
    {
        $connection = $this->db->connection();
        $since = Carbon::today()->subYear()->toDateString();

        try {
            $this->lines($connection);

            $connection->transaction(function () use ($connection, $since): void {
                // One build at a time: the daily task and an import's can overlap, and the second's delete does not
                // see rows the first has not committed — the table would hold both. SQLite has one writer anyway.
                if ($connection->getDriverName() === 'pgsql') {
                    $connection->select("select pg_advisory_xact_lock(hashtext('" . self::TABLE . "'))");
                }

                $connection->table(self::TABLE)->delete();
                $connection->table(self::PERIODS_TABLE)->delete();

                foreach ([self::PERIOD_ALL => null, self::PERIOD_YEAR => $since] as $period => $from) {
                    $this->period($connection, $period, $from);
                    $connection->table(self::PERIODS_TABLE)->insert(['period' => $period, 'since' => $from, 'built_at' => Carbon::now()]);
                }
            });
        } finally {
            // Not left behind on a long-lived worker's connection, whether the build finished or not.
            $connection->statement('drop table if exists ' . self::PLACED);
            $connection->statement('drop table if exists ' . self::LINES);
        }
    }

    /**
     * Every record once per supplier — a contract won jointly is a line per winner, `first` on one of them — with
     * its day, value, parties, CPV, contract type, and where its authority and that line's supplier are.
     */
    private function lines(Connection $connection): void
    {
        $contracts = (new SeapContract())->getTable();
        $acquisitions = (new SeapDirectAcquisition())->getTable();
        $parties = (new SeapParty())->getTable();
        $places = (new PlaceName())->getTable();
        $winners = SeapContract::WINNERS_TABLE;

        $connection->statement('drop table if exists ' . self::PLACED);
        $connection->statement('drop table if exists ' . self::LINES);
        $connection->statement('create temporary table ' . self::LINES . " as
            select l.kind, l.id, l.day, l.value_bani, l.authority_id, l.supplier_id, l.cpv_code,
                   coalesce(l.contract_type_id, 0) as contract_type_id, l.first,
                   pa.county_siruta_code as a_county, pa.locality_siruta_code as a_locality,
                   ps.locality_siruta_code as s_locality
              from (
                select 'contract' as kind, c.id, c.contract_date as day, c.value_bani, c.authority_id,
                       w.party_id as supplier_id, c.cpv_code, c.contract_type_id,
                       case when row_number() over (partition by c.id order by w.party_id) = 1 then 1 else 0 end as first
                  from {$contracts} c left join {$winners} w on w.contract_id = c.id
                union all
                select 'direct_acquisition', d.id, d.finalized_at, case when d.value_suspect then null else d.value_bani end,
                       d.authority_id, d.supplier_id, d.cpv_code, d.contract_type_id, 1
                  from {$acquisitions} d where d.superseded_by_id is null
              ) l
              left join {$parties} a on a.id = l.authority_id left join {$places} pa on pa.id = a.place_name_id
              left join {$parties} s on s.id = l.supplier_id left join {$places} ps on ps.id = s.place_name_id");

        // Each record once per locality it touches — its authority's, each winner's — for "either side" of a place:
        // joined once here, then read as it is for every period.
        $connection->statement('create temporary table ' . self::PLACED . ' as
            select t.locality, l.kind, l.day, l.value_bani, l.authority_id, l.cpv_code, l.contract_type_id
              from (
                select kind, id, a_locality as locality from ' . self::LINES . ' where a_locality is not null
                union
                select kind, id, s_locality from ' . self::LINES . ' where s_locality is not null
              ) t join ' . self::LINES . ' l on l.kind = t.kind and l.id = t.id and l.first = 1');

        // Working tables are never analysed on their own; without it the planner guesses their size.
        if ($connection->getDriverName() === 'pgsql') {
            $connection->statement('analyze ' . self::LINES);
            $connection->statement('analyze ' . self::PLACED);
        }
    }

    /** @param  string|null  $from  the first day the period counts; null for all time */
    private function period(Connection $connection, string $period, ?string $from): void
    {
        $lines = self::LINES;
        $placed = self::PLACED;
        $in = $from === null ? '1 = 1' : 'l.day >= ?';
        $bind = $from === null ? [] : [$from];
        $month = $connection->getDriverName() === 'pgsql' ? "to_char(l.day, 'YYYY-MM')" : "strftime('%Y-%m', l.day)";
        $value = 'coalesce(sum(l.value_bani), 0)';
        $insert = 'insert into ' . self::TABLE . ' (period, scope, side, dimension, key, kind, contract_type_id, records, value_bani, authorities, suppliers) ';
        $p = $connection->getPdo()->quote($period);

        // Everywhere: the total of each kind and of both, with how many authorities and suppliers.
        foreach (['l.kind' => 'l.kind', "'all'" => null] as $kind => $group) {
            $by = $group === null ? '' : " group by {$group}";
            $connection->insert($insert . "select {$p}, '', '', 'total', '', {$kind}, null, count(*) filter (where l.first = 1),
                    coalesce(sum(l.value_bani) filter (where l.first = 1), 0), count(distinct l.authority_id), count(distinct l.supplier_id)
                from {$lines} l where {$in}{$by}", $bind);
            // A locality, either side: the records that touch it and their authorities, joined to its suppliers —
            // those of the lines whose authority or own winner is there — each counted once, in one pass apiece.
            $kindOf = $group === null ? "'all'" : 'kind';
            $groupKind = $group === null ? '' : ', kind';
            $connection->insert(
                $insert . "select {$p}, 'l:' || r.locality, 'either', 'total', '', r.kind, null, r.n, r.v, r.a, coalesce(s.n, 0)
                from (select l.locality, {$kind} as kind, count(*) as n, {$value} as v, count(distinct l.authority_id) as a
                        from {$placed} l where {$in} group by l.locality" . ($group === null ? '' : ", {$group}") . ") r
                left join (select locality, {$kindOf} as kind, count(distinct supplier_id) as n from (
                        select l.a_locality as locality, l.kind, l.supplier_id from {$lines} l where l.supplier_id is not null and l.a_locality is not null and {$in}
                        union
                        select l.s_locality, l.kind, l.supplier_id from {$lines} l where l.supplier_id is not null and l.s_locality is not null and {$in}
                    ) q group by locality{$groupKind}) s on s.locality = r.locality and s.kind = r.kind",
                $from === null ? [] : [$from, $from, $from]
            );
        }

        // Months, by kind: everywhere, and in a locality on either side.
        $connection->insert($insert . "select {$p}, '', '', 'month', {$month}, l.kind, null, count(*), {$value}, null, null
            from {$lines} l where l.first = 1 and l.day is not null and {$in} group by {$month}, l.kind", $bind);
        $connection->insert($insert . "select {$p}, 'l:' || l.locality, 'either', 'month', {$month}, l.kind, null, count(*), {$value}, null, null
            from {$placed} l where l.day is not null and {$in} group by l.locality, {$month}, l.kind", $bind);

        // The rankings, by kind and contract type; the lines without a type are summed from them below.
        $ranked = [
            // Everywhere.
            ["''", "''", 'authority', 'l.authority_id', 'l.first = 1 and l.authority_id is not null', ''],
            ["''", "''", 'supplier', 'l.supplier_id', 'l.supplier_id is not null', ''],
            ["''", "''", 'cpv', 'l.cpv_code', 'l.first = 1 and l.cpv_code is not null', ''],
            ["''", "''", 'locality', 'l.a_locality', 'l.first = 1 and l.a_locality is not null', ''],
            // A locality's authorities, its suppliers; a county's localities, where the authority is.
            ["'l:' || l.a_locality", "'authority'", 'authority', 'l.authority_id', 'l.first = 1 and l.a_locality is not null and l.authority_id is not null', 'l.a_locality'],
            ["'l:' || l.s_locality", "'supplier'", 'supplier', 'l.supplier_id', 'l.s_locality is not null and l.supplier_id is not null', 'l.s_locality'],
            ["'c:' || l.a_county", "'authority'", 'locality', 'l.a_locality', 'l.first = 1 and l.a_county is not null and l.a_locality is not null', 'l.a_county'],
        ];

        foreach ($ranked as [$scope, $side, $dimension, $key, $where, $scopeKey]) {
            $connection->insert($insert . "select {$p}, {$scope}, {$side}, '{$dimension}', {$key}, l.kind, l.contract_type_id, count(*), {$value}, null, null
                from {$lines} l where {$where} and {$in} group by " . ($scopeKey === '' ? '' : "{$scopeKey}, ") . "{$key}, l.kind, l.contract_type_id", $bind);
        }

        // A locality's CPV codes, either side.
        $connection->insert($insert . "select {$p}, 'l:' || l.locality, 'either', 'cpv', l.cpv_code, l.kind, l.contract_type_id, count(*), {$value}, null, null
            from {$placed} l where l.cpv_code is not null and {$in} group by l.locality, l.cpv_code, l.kind, l.contract_type_id", $bind);

        // Everywhere, each ranked key of each kind, all types; then of both kinds: a national ranking reads them top
        // first, out of hundreds of thousands. A place's few lines are summed when read, and not kept twice.
        $rankings = "period = {$p} and scope = '' and dimension in ('authority', 'supplier', 'cpv', 'locality')";
        $connection->insert($insert . 'select period, scope, side, dimension, key, kind, null, sum(records), sum(value_bani), null, null
            from ' . self::TABLE . " where {$rankings} and contract_type_id is not null group by period, scope, side, dimension, key, kind");
        $connection->insert($insert . "select period, scope, side, dimension, key, 'all', null, sum(records), sum(value_bani), null, null
            from " . self::TABLE . " where {$rankings} and contract_type_id is null and kind <> 'all' group by period, scope, side, dimension, key");
    }
}
