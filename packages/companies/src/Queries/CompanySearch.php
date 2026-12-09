<?php

declare(strict_types=1);

namespace Kern\Companies\Queries;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Kern\Companies\Config\SearchConfig;
use Kern\Companies\Enums\CaenRevision;
use Kern\Companies\Enums\CompanyStatus;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyCaen;
use Kern\Companies\Models\PlaceName;
use Kern\Companies\Support\FiscalCode;

/**
 * Finding a company fast (ADR 0032): by CUI in one hop off the unique key, or by name despite accents and
 * case, names that begin with the term first ({@see named()}). On SQLite the name is folded by a plain
 * case-folded LIKE, enough for the test lane. The term's LIKE wildcards are escaped, so a name with
 * a percent or underscore searches for that character, not for "anything".
 *
 * Every list puts the living companies first ({@see CompanyStatus::ORDER_SQL}), then orders as each method says.
 * Each list reads that order off an index made for it, so a page is read without sorting every match.
 */
final readonly class CompanySearch
{
    public function __construct(private SearchConfig $config)
    {
    }

    public function byCui(string $cui): ?Company
    {
        $normalized = FiscalCode::normalize($cui);

        return $normalized === null ? null : Company::query()->where('cui', $normalized)->first();
    }

    /**
     * Companies coded with a CAEN activity, optionally in a named revision and narrowed by name. By default
     * this matches a company's principal activity (`caen_code`) *or* any activity it is authorised for
     * (`ext_company_caen`, joined by `reg_com`); pass `$includeAuthorized = false` to match the principal
     * one only. The revision narrows the principal match, which the record keeps per revision; the
     * authorised set carries the edition as ONRC's `VER_CAEN_AUTORIZAT` code, so a revision narrows it there
     * too (Rev.2 = edition "2", Rev.3 = edition "3").
     *
     * ## Living first, then by registration number, unless a name narrows it
     *
     * A common code has tens of thousands of companies (6201: 76 000). Sorted by name, every one of them would
     * be fetched to keep the first page — seconds. By standing and registration number, the register is read off
     * `ext_companies_by_standing_reg_com`, already in that order, each company checked against the code's set, and
     * only until the page is full: tens of milliseconds. With a name, the name's trigram
     * index narrows it first and the result is by name; the activity is then checked per company, off the
     * unique key that leads with `reg_com`.
     *
     * @return Collection<int, Company>
     */
    public function byCaen(string $code, ?string $revision = null, ?string $term = null, bool $includeAuthorized = true): Collection
    {
        $code = trim($code);

        if ($code === '') {
            return new Collection();
        }

        $revision = $revision !== null && trim($revision) !== '' ? trim($revision) : null;
        $version = $revision === null ? null : CaenRevision::tryFrom($revision)?->datagovVersion();
        $limit = $this->config->maxResults;

        $principal = Company::query()->toBase()->select('reg_com')->where('caen_code', $code)->whereNotNull('reg_com')
            ->when($revision !== null, static fn ($q) => $q->where('caen_revision', $revision));
        $authorized = CompanyCaen::query()->toBase()->select('reg_com')->where('caen_code', $code)
            ->when($version !== null, static fn ($q) => $q->where('caen_version', $version));

        if ($term !== null && trim($term) !== '') {
            $like = '%' . addcslashes(trim($term), '%_\\') . '%';
            $column = DB::connection()->getDriverName() === 'pgsql'
                ? "kern_unaccent(lower(name)) like kern_unaccent(lower(?)) escape '\\'"
                : "lower(name) like lower(?) escape '\\'";

            return Company::query()
                ->whereRaw($column, [$like])
                ->where(static function (Builder $match) use ($principal, $authorized, $includeAuthorized): void {
                    $match->whereIn('reg_com', $principal);

                    if ($includeAuthorized) {
                        $match->orWhereIn('reg_com', $authorized);
                    }
                })
                ->orderByRaw(CompanyStatus::ORDER_SQL)->orderBy('name')->orderBy('cui')->limit($limit)->get();
        }

        $companies = (new Company())->getTable();
        $matched = $includeAuthorized ? $principal->union($authorized) : $principal;

        return new Collection(self::standingByStanding(
            static fn (): Builder => Company::query()->select("{$companies}.*")
                ->joinSub($matched, 'matched', 'matched.reg_com', '=', "{$companies}.reg_com")
                ->orderBy("{$companies}.reg_com")->orderBy("{$companies}.cui"),
            0,
            $limit,
        ));
    }

    /**
     * Companies by name, in the order {@see page()} gives a name.
     *
     * @return Collection<int, Company>
     */
    public function byName(string $term, ?int $limit = null): Collection
    {
        $term = trim($term);

        if ($term === '') {
            return new Collection();
        }

        $limit = max(1, min($limit ?? $this->config->maxResults, $this->config->maxResults));

        return new Collection(self::named(Company::query(), $term, 0, $limit));
    }

    /**
     * A page of the companies a filter names, and whether there is a next one — never how many in all, which would
     * read every match where a page reads its own and one more. The living first, then in the order each start
     * reads fastest: for a name, as {@see named()}; by registration number for an activity alone (as
     * {@see byCaen()}); by CUI for a place alone, or for none — all off the indexes that hold the standing's order.
     */
    public function page(CompanyFilter $filter, int $page, int $perPage): CompanyPage
    {
        $term = $filter->term === null ? '' : trim($filter->term);
        $cui = $term !== '' && preg_match('/\p{L}/u', str_ireplace('RO', '', $term)) !== 1 ? FiscalCode::normalize($term) : null;
        $companies = (new Company())->getTable();
        // Its own columns only: a join below brings others.
        $query = Company::query()->select("{$companies}.*");
        $ordered = static fn (Builder $query): Builder => $query->orderBy("{$companies}.cui");
        $living = static fn (Builder $query): Builder => $query->orderByRaw(CompanyStatus::ORDER_SQL);
        $byStanding = false;
        $name = null;

        if ($cui !== null) {
            $query->where("{$companies}.cui", $cui);
        } elseif ($term !== '') {
            $name = $term;
        }

        if ($filter->caen !== null) {
            $revision = $filter->caenRevision;
            $version = $revision === null ? null : CaenRevision::tryFrom($revision)?->datagovVersion();
            $principal = Company::query()->toBase()->select('reg_com')->where('caen_code', $filter->caen)->whereNotNull('reg_com')
                ->when($revision !== null, static fn ($q) => $q->where('caen_revision', $revision));
            $authorized = CompanyCaen::query()->toBase()->select('reg_com')->where('caen_code', $filter->caen)
                ->when($version !== null, static fn ($q) => $q->where('caen_version', $version));

            if ($term === '') {
                $query->joinSub($principal->union($authorized), 'matched', 'matched.reg_com', '=', "{$companies}.reg_com");
                $ordered = static fn (Builder $query): Builder => $query->orderBy("{$companies}.reg_com")->orderBy("{$companies}.cui");
                $byStanding = true;
            } else {
                $query->where(static fn (Builder $match) => $match->whereIn("{$companies}.reg_com", $principal)->orWhereIn("{$companies}.reg_com", $authorized));
            }
        }

        if ($filter->county !== null || $filter->locality !== null) {
            $query->whereIn("{$companies}.place_name_id", PlaceName::query()->toBase()->select('id')
                ->when($filter->county !== null, static fn ($q) => $q->where('county_siruta_code', $filter->county))
                ->when($filter->locality !== null, static fn ($q) => $q->where('locality_siruta_code', $filter->locality)));
        }

        /** @var list<Company> $found */
        $found = $name !== null
            ? self::named($query, $name, ($page - 1) * $perPage, $perPage + 1)
            : ($byStanding
            ? self::standingByStanding(static fn (): Builder => $ordered(clone $query), ($page - 1) * $perPage, $perPage + 1)
            : array_values($ordered($living($query))->offset(($page - 1) * $perPage)->limit($perPage + 1)->get()->all()));

        return new CompanyPage(companies: array_slice($found, 0, $perPage), hasMore: count($found) > $perPage);
    }

    /**
     * The companies whose name holds `$term`, of those `$base` narrows to: first the names that begin with it, then
     * the rest — each the living first; the first alphabetically, the rest by CUI. "construct" puts CONSTRUCT SRL on
     * top, above the hundred thousand names that merely contain the word.
     *
     * Each part is read one standing at a time, off an index that holds that order
     * (`ext_companies_by_standing_name`, `ext_companies_by_standing`), so a common word reads a page and stops, where
     * ranking every match by likeness sorted them all: "srl" took four seconds. A rare word is found off the
     * name's trigram index, as before. The name is compared folded — lower case, no accents — and in the C
     * collation, byte by byte, which is what lets the index answer "begins with" as a range.
     *
     * @param  Builder<Company>  $base
     * @return list<Company>
     */
    private static function named(Builder $base, string $term, int $skip, int $take): array
    {
        $escaped = addcslashes($term, '%_\\');
        $pgsql = DB::connection()->getDriverName() === 'pgsql';
        // Unqualified: nothing joined here has a `name` of its own.
        // As the indexes hold it: the trigram index the name as folded, the standing index's copy also in the C
        // collation — which an expression must name for that index to serve it, and must not for the trigram one.
        $folded = $pgsql ? 'kern_unaccent(lower(name))' : 'lower(name)';
        $ordered = $pgsql ? $folded . ' collate "C"' : $folded;
        $pattern = $pgsql ? 'kern_unaccent(lower(?))' : 'lower(?)';
        $table = (new Company())->getTable();

        $begins = static fn (): Builder => (clone $base)
            ->whereRaw("{$ordered} like {$pattern} escape '\\'", [$escaped . '%'])
            ->orderByRaw($ordered)->orderBy("{$table}.cui");
        $within = static fn (): Builder => (clone $base)
            ->whereRaw("{$folded} like {$pattern} escape '\\'", ['%' . $escaped . '%'])
            ->whereRaw("{$folded} not like {$pattern} escape '\\'", [$escaped . '%'])
            ->orderBy("{$table}.cui");

        return self::inTurn([...self::byStanding($begins), ...self::byStanding($within)], $skip, $take);
    }

    /**
     * A list read one standing at a time, the living first: `$list` is the list's own query, in its own order, and
     * each standing narrows it — off the index that leads with the standing, merged with the list's set in one
     * pass. Read as one query ordered by the standing, Postgres hashes the set and sorts every match instead: an
     * activity's list went from a tenth of a second to two. A page is usually filled by the first standing; each
     * reads at most the rows before the page and the page itself (a list stops at page 50, so about a thousand).
     *
     * @param  Closure(): Builder<Company>  $list
     * @return list<Company>
     */
    private static function standingByStanding(Closure $list, int $skip, int $take): array
    {
        return self::inTurn(self::byStanding($list), $skip, $take);
    }

    /**
     * `$list` narrowed to each standing, the living first.
     *
     * @param  Closure(): Builder<Company>  $list
     * @return list<Closure(): Builder<Company>>
     */
    private static function byStanding(Closure $list): array
    {
        /** @var literal-string $atPlace the standing's own order, no input */
        $atPlace = '(' . CompanyStatus::ORDER_SQL . ') = ?';

        return array_map(static fn (int $place): Closure => static fn (): Builder => $list()->whereRaw($atPlace, [$place]), CompanyStatus::ORDER_PLACES);
    }

    /**
     * The rows from `$skip` on, `$take` of them, of the lists one after another — each read only as far as the page
     * needs: at most the rows before the page and the page itself.
     *
     * @param  list<Closure(): Builder<Company>>  $lists
     * @return list<Company>
     */
    private static function inTurn(array $lists, int $skip, int $take): array
    {
        $found = [];

        foreach ($lists as $list) {
            $rows = array_values($list()->limit($skip + $take)->get()->all());

            if (count($rows) <= $skip) {
                $skip -= count($rows);

                continue;
            }

            foreach (array_slice($rows, $skip, $take) as $company) {
                $found[] = $company;
            }

            $take -= count($rows) - $skip;
            $skip = 0;

            if ($take <= 0) {
                break;
            }
        }

        return $found;
    }
}
