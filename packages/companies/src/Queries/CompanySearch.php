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
     * @return Collection<int, Company>
     */
    public function byCaen(string $code, ?string $revision = null, ?string $term = null, bool $includeAuthorized = true): Collection
    {
        $code = trim($code);

        if ($code === '') {
            return new Collection();
        }

        $revision = $revision !== null && trim($revision) !== '' ? trim($revision) : null;

        $query = Company::query()->where(function (Builder $outer) use ($code, $revision, $includeAuthorized): void {
            $outer->where(function (Builder $principal) use ($code, $revision): void {
                $principal->where('caen_code', $code);

                if ($revision !== null) {
                    $principal->where('caen_revision', $revision);
                }
            });

            if ($includeAuthorized) {
                $authorized = CompanyCaen::query()->where('caen_code', $code);

                $version = $revision === null ? null : CaenRevision::tryFrom($revision)?->datagovVersion();
                if ($version !== null) {
                    $authorized->where('caen_version', $version);
                }

                $outer->orWhereIn('reg_com', $authorized->select('reg_com'));
            }
        });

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
