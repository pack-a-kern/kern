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
 * Only a company whose standing differs is written, a slice of the register at a time: a monthly import changes
 * thousands of standings, not four million, and no statement holds the whole table.
 *
 * How many are active is counted once the whole register is brought up to date, and kept: a page that shows it
 * reads the number, never counts millions of rows — not even once, when none is kept yet (after a cache flush, a
 * first deploy): it is then unknown until `companies:refresh-standings --count` or the next import. A single
 * company's check does not recount it.
 */
final readonly class CompanyStandings
{
    /** Companies per statement, read off the primary key in order. */
    private const SLICE = 50000;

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
        $companies = (new Company())->getTable();
        $changed = 0;
        $after = '';

        while (true) {
            /** @var list<string> $slice */
            $slice = Company::query()->toBase()->where('cui', '>', $after)->orderBy('cui')->limit(self::SLICE)->pluck('cui')->all();

            if ($slice === []) {
                $this->recount();

                return $changed;
            }

            $first = $slice[0];
            $after = $slice[count($slice) - 1];
            $changed += $this->write(static fn ($query) => $query->whereBetween("{$companies}.cui", [$first, $after]));
        }
    }

    /**
     * Bring up to date the standing of every company last written at `$now` — what a merge stamped as it added,
     * rewrote, lost or found again a company ({@see \Kern\Companies\Sources\Onrc\CompanyMerge}) — and of every
     * company with none yet; returns how many changed. One pass, over those rows only: between two editions a few
     * thousand, not the whole register. The second half is what makes it safe to stop: a run killed after its merge
     * committed leaves the new companies with no standing, and the next run's merge stamps nothing (it finds them
     * held) — they are found by having none.
     */
    public function refreshTouchedAt(string $now): int
    {
        $companies = (new Company())->getTable();

        return $this->write(static fn ($query) => $query->where(
            static fn ($touched) => $touched->where("{$companies}.updated_at", $now)->orWhereNull("{$companies}.status"),
        ));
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
