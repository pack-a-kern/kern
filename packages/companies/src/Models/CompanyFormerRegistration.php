<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Kern\Companies\Enums\CompanyStatus;
use Kern\Companies\Models\Concerns\HasPlace;
use Kern\Companies\Sources\Onrc\CompanyStanding;

/**
 * A registration a company held before the one it lives under — see the migration that creates
 * `ext_company_former_registrations`. Joins to the company by `cui`, to its states by `reg_com`.
 *
 * @property int $id
 * @property string $cui
 * @property string|null $reg_com
 * @property string $name
 * @property string|null $legal_form
 * @property int|null $place_name_id
 * @property-read PlaceName|null $place
 * @property string|null $address
 * @property string|null $postal_code
 * @property Carbon|null $registered_at
 * @property CompanyStatus|null $status read with {@see scopeWithStatus()}
 */
final class CompanyFormerRegistration extends Model
{
    use HasPlace;

    protected $table = 'ext_company_former_registrations';

    public $timestamps = false;

    /** @var list<string> */
    protected $guarded = ['id'];

    /** @var array<string, string> */
    protected $casts = ['registered_at' => 'date', 'status' => CompanyStatus::class];

    /**
     * Read each with its standing, off its own registration number ({@see CompanyStanding::of()}).
     *
     * @param  Builder<self>  $query
     */
    public function scopeWithStatus(Builder $query): void
    {
        $table = $query->getQuery()->getGrammar()->wrapTable($this->getTable());

        $query->addSelect("{$this->getTable()}.*")
            ->selectRaw(CompanyStanding::of($this->getConnection(), "{$table}.reg_com", "{$table}.cui") . ' as status');
    }
}
