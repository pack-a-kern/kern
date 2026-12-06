<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Seap;

use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use Kern\Companies\Models\CompanyProcurementStat;
use Kern\Companies\Models\SeapContract;
use Kern\Companies\Models\SeapDirectAcquisition;
use Kern\Companies\Models\SeapParty;

/**
 * The per-company procurement roll-up (`ext_company_procurement_stats`): for every Romanian company that won
 * something, how many contracts and direct acquisitions, their value and their first and last date (ADR 0032).
 *
 * Rebuilt whole after an import, in one grouped statement: a report read again can move a contract to another
 * winner, and the company it left is in no list of companies the report could name. A contract won jointly
 * counts in full for each of its winners — what each of them took part in.
 */
final readonly class ProcurementStats
{
    public function __construct(private DatabaseManager $db)
    {
    }

    public function rebuild(): void
    {
        $connection = $this->db->connection();
        $parties = (new SeapParty())->getTable();
        $contracts = (new SeapContract())->getTable();
        $acquisitions = (new SeapDirectAcquisition())->getTable();
        $now = Carbon::now()->toDateTimeString();

        $won = $connection->table(SeapContract::WINNERS_TABLE . ' as w')
            ->join("{$contracts} as c", 'c.id', '=', 'w.contract_id')
            ->join("{$parties} as p", 'p.id', '=', 'w.party_id')
            ->whereNotNull('p.cui')
            ->select(['p.cui', 'c.value_bani', 'c.contract_date as won_on'])
            ->unionAll(
                // A replaced acquisition is counted once, as its correction; a suspect value is not summed.
                $connection->table("{$acquisitions} as d")
                    ->join("{$parties} as p", 'p.id', '=', 'd.supplier_id')
                    ->whereNotNull('p.cui')
                    ->whereNull('d.superseded_by_id')
                    ->select('p.cui')
                    ->selectRaw('case when d.value_suspect then null else d.value_bani end as value_bani')
                    ->addSelect('d.finalized_at as won_on'),
            );

        $connection->transaction(static function () use ($connection, $won, $now): void {
            CompanyProcurementStat::query()->delete();
            CompanyProcurementStat::query()->insertUsing(
                ['cui', 'contracts_count', 'total_value_bani', 'first_finalized_at', 'last_finalized_at', 'created_at', 'updated_at'],
                $connection->query()
                    ->fromSub($won, 'won')
                    ->groupBy('cui')
                    ->select('cui')
                    ->selectRaw('count(*), coalesce(sum(value_bani), 0), min(won_on), max(won_on), ? , ?', [$now, $now]),
            );
        });
    }
}
