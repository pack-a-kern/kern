<?php

declare(strict_types=1);

namespace Kern\Companies\Queries;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Kern\Companies\Config\SearchConfig;
use Kern\Companies\Enums\CaenRevision;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyCaen;
use Kern\Companies\Models\PlaceName;
use Kern\Companies\Support\FiscalCode;

/**
 * Finding a company fast (ADR 0032): by CUI in one hop off the unique key, or by name despite accents and
 * case. On Postgres the name search reads the trigram index and ranks by similarity; on SQLite it is a
 * plain case-folded LIKE, enough for the test lane. The term's LIKE wildcards are escaped, so a name with
 * a percent or underscore searches for that character, not for "anything".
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
     * ## Ordered by registration number, unless a name narrows it
     *
     * A common code has tens of thousands of companies (6201: 76 000). Sorted by name, every one of them would
     * be fetched to keep the first page — seconds. By registration number, both sides come off their indexes
     * alone (`ext_companies_by_caen`, `ext_company_caen_by_code`), already in that order, and companies are
     * fetched only until the page is full — a number with no company row is passed over, not a gap in the
     * page: tens of milliseconds. With a name, the name's trigram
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
                ->orderBy('name')->orderBy('cui')->limit($limit)->get();
        }

        $companies = (new Company())->getTable();

        return Company::query()->select("{$companies}.*")
            ->joinSub($includeAuthorized ? $principal->union($authorized) : $principal, 'matched', 'matched.reg_com', '=', "{$companies}.reg_com")
            ->orderBy("{$companies}.reg_com")->orderBy("{$companies}.cui")->limit($limit)->get();
    }

    /**
     * @return Collection<int, Company>
     */
    public function byName(string $term, ?int $limit = null): Collection
    {
        $term = trim($term);

        if ($term === '') {
            return new Collection();
        }

        $limit = max(1, min($limit ?? $this->config->maxResults, $this->config->maxResults));
        $like = '%' . addcslashes($term, '%_\\') . '%';
        $query = Company::query();

        if (DB::connection()->getDriverName() === 'pgsql') {
            $query->whereRaw("kern_unaccent(lower(name)) like kern_unaccent(lower(?)) escape '\\'", [$like])
                ->orderByRaw('similarity(kern_unaccent(lower(name)), kern_unaccent(lower(?))) desc', [$term])
                ->orderBy('name')
                ->orderBy('cui');
        } else {
            $query->whereRaw("lower(name) like lower(?) escape '\\'", [$like])
                ->orderBy('name')
                ->orderBy('cui');
        }

        return $query->limit($limit)->get();
    }

    /**
     * A page of the companies a filter names, and whether there is a next one — never how many in all, which would
     * read every match where a page reads its own and one more. The order is the
     * one each start reads fastest: by likeness to a name; by registration number for an activity alone (off its
     * indexes, as {@see byCaen()}); by CUI for a place alone.
     */
    public function page(CompanyFilter $filter, int $page, int $perPage): CompanyPage
    {
        $term = $filter->term === null ? '' : trim($filter->term);
        $cui = $term !== '' && preg_match('/\p{L}/u', str_ireplace('RO', '', $term)) !== 1 ? FiscalCode::normalize($term) : null;
        $companies = (new Company())->getTable();
        // Its own columns only: a join below brings others.
        $query = Company::query()->select("{$companies}.*");
        $ordered = static fn (Builder $query): Builder => $query->orderBy("{$companies}.cui");

        if ($cui !== null) {
            $query->where("{$companies}.cui", $cui);
        } elseif ($term !== '') {
            $like = '%' . addcslashes($term, '%_\\') . '%';
            $pgsql = DB::connection()->getDriverName() === 'pgsql';
            // Unqualified: nothing joined here has a `name` of its own.
            $query->whereRaw($pgsql ? "kern_unaccent(lower(name)) like kern_unaccent(lower(?)) escape '\\'" : "lower(name) like lower(?) escape '\\'", [$like]);
            $ordered = static fn (Builder $query): Builder => ($pgsql
                ? $query->orderByRaw('similarity(kern_unaccent(lower(name)), kern_unaccent(lower(?))) desc', [$term])
                : $query)->orderBy("{$companies}.name")->orderBy("{$companies}.cui");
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
        $found = array_values($ordered($query)->offset(($page - 1) * $perPage)->limit($perPage + 1)->get()->all());

        return new CompanyPage(companies: array_slice($found, 0, $perPage), hasMore: count($found) > $perPage);
    }
}
