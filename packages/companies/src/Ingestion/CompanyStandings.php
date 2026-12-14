<?php

declare(strict_types=1);

namespace Kern\Companies\Ingestion;

use Illuminate\Contracts\Cache\Repository as Cache;
use Kern\Companies\Enums\CompanyStatus;
use Kern\Companies\Models\Company;
use Kern\Companies\Sources\Onrc\CompanyStanding;
use Kern\Companies\Support\Value;

/**
 * Keeps `ext_companies.status` — each company's standing ({@see CompanyStanding::of()}) — in step with what it is
 * read from: after an ONRC import (its states, its firms), for the whole register; after ANAF answers, for the
 * companies it was asked about. Stored so a page, a filter and a count read one indexed column instead of
 * working the standing out per company.
 *
 * Many at once — the register, an import's touched companies — are worked out in one pass ({@see
 * CompanyStanding::joined()}): the states grouped once and joined, not looked up per company, which on a server
 * whose database does not hold the register in memory is millions of reads from disk. A handful is looked up per
 * company ({@see CompanyStanding::of()}). Either way only a company whose standing differs is written: a monthly
 * import changes thousands of standings, not four million.
 *
 * How many are active is counted once the whole register is brought up to date, and kept: a page that shows it
 * reads the number, never counts millions of rows — not even once, when none is kept yet (after a cache flush, a
 * first deploy): it is then unknown until `companies:refresh-standings --count` or the next import. A single
 * company's check does not recount it.
 */
final readonly class CompanyStandings
{
    private const ACTIVE_COUNT = 'companies:standings:active';

    public function __construct(private Cache $cache)
    {
    }

    /** How many companies are active, as of the last full refresh; null while none is kept. */
    public function activeCount(): ?int
    {
        // A cache store may give the number back as text.
        return Value::intOrNull($this->cache->get(self::ACTIVE_COUNT));
    }

    /** Count the active companies again and keep the number; returns it. */
    public function recount(): int
    {
        $count = self::countActive();
        $this->cache->forever(self::ACTIVE_COUNT, $count);

        return $count;
    }

    /** Bring every company's standing up to date; returns how many changed. */
    public function refreshAll(): int
    {
        $changed = $this->writeMany(null, []);
        $this->recount();

        return $changed;
    }

    /**
     * Bring up to date the standing of every company last written at `$now` — what a merge stamped as it added,
     * rewrote, lost or found again a company ({@see \Kern\Companies\Sources\Onrc\CompanyMerge}) — and of every
     * company with none yet; returns how many changed. One pass, writing those rows only: between two editions a
     * few thousand, not the whole register. The second half catches a company another source added with no
     * standing, and one left without by a run stopped before this — the next run's merge stamps nothing it holds.
     */
    public function refreshTouchedAt(string $now): int
    {
        return $this->writeMany('standing_company.updated_at = ? or standing_company.status is null', [$now]);
    }

    /**
     * Bring these companies' standings up to date; returns how many changed.
     *
     * @param  list<string>  $cuis  normalised CUIs
     */
    public function refresh(array $cuis): int
    {
        $companies = (new Company())->getTable();

        return $cuis === [] ? 0 : $this->write(static fn ($query) => $query->whereIn("{$companies}.cui", $cuis));
    }

    private static function countActive(): int
    {
        return Company::query()->where('status', CompanyStatus::Active->value)->count();
    }

    /**
     * The standings of the companies `$narrow` keeps (all, when null), in one statement: each worked out by the
     * join ({@see CompanyStanding::joined()}), only those that differ written.
     *
     * @param  literal-string|null  $narrow  a condition over `standing_company`, the company
     * @param  list<string>  $bindings  its values
     */
    private function writeMany(?string $narrow, array $bindings): int
    {
        $connection = (new Company())->getConnection();
        $table = $connection->getQueryGrammar()->wrapTable((new Company())->getTable());
        [$joins, $standing] = CompanyStanding::joined($connection, 'standing_company.reg_com', 'standing_company.cui');
        $where = $narrow === null ? '' : "where {$narrow}";
        $differs = $connection->getDriverName() === 'pgsql'
            ? "{$table}.status is distinct from standing_new.status"
            : "{$table}.status is not standing_new.status";

        // `update … from` joins once (Postgres; SQLite since 3.33).
        return $connection->affectingStatement(
            "update {$table} set status = standing_new.status from (select standing_company.cui, {$standing} as status "
            . "from {$table} standing_company {$joins} {$where}) standing_new where standing_new.cui = {$table}.cui and {$differs}",
            $bindings,
        );
    }

    /** @param  callable(\Illuminate\Database\Query\Builder): mixed  $narrow */
    private function write(callable $narrow): int
    {
        $model = new Company();
        $connection = $model->getConnection();
        $table = $connection->getQueryGrammar()->wrapTable($model->getTable());
        $standing = CompanyStanding::of($connection, "{$table}.reg_com", "{$table}.cui");

        $query = $connection->table($model->getTable());
        $narrow($query);

        return $query->where(static fn ($differs) => $differs->whereNull('status')->orWhereRaw("status <> ({$standing})"))
            ->update(['status' => $connection->raw("({$standing})")]);
    }
}
