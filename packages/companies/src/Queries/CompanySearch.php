<?php

declare(strict_types=1);

namespace Kern\Companies\Queries;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Kern\Companies\Config\SearchConfig;
use Kern\Companies\Models\Company;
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
     * Companies coded with a CAEN activity, optionally in a named revision and narrowed by name. Filters on
     * the principal activity (`caen_code`), the one the record keeps per company.
     *
     * @return Collection<int, Company>
     */
    public function byCaen(string $code, ?string $revision = null, ?string $term = null): Collection
    {
        $code = trim($code);

        if ($code === '') {
            return new Collection();
        }

        $query = Company::query()->where('caen_code', $code);

        if ($revision !== null && trim($revision) !== '') {
            $query->where('caen_revision', trim($revision));
        }

        if ($term !== null && trim($term) !== '') {
            $like = '%' . addcslashes(trim($term), '%_\\') . '%';
            $column = DB::connection()->getDriverName() === 'pgsql'
                ? 'kern_unaccent(lower(name)) like kern_unaccent(lower(?))'
                : 'lower(name) like lower(?)';
            $query->whereRaw($column, [$like]);
        }

        return $query->orderBy('name')->orderBy('id')->limit($this->config->maxResults)->get();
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
            $query->whereRaw('kern_unaccent(lower(name)) like kern_unaccent(lower(?))', [$like])
                ->orderByRaw('similarity(kern_unaccent(lower(name)), kern_unaccent(lower(?))) desc', [$term])
                ->orderBy('name')
                ->orderBy('id');
        } else {
            $query->whereRaw('lower(name) like lower(?)', [$like])
                ->orderBy('name')
                ->orderBy('id');
        }

        return $query->limit($limit)->get();
    }
}
