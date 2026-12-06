<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Kern\Companies\Enums\CaenRevision;
use Kern\Companies\Enums\CompanyStatus;
use Kern\Companies\Models\Concerns\HasPlace;
use Kern\Companies\Sources\Onrc\CompanyStanding;

/**
 * A Romanian company's public identity — see the migration that creates `ext_companies`. Keyed
 * by CUI. Its standing is not a column: a query that shows it asks for it ({@see scopeWithStatus()}).
 *
 * @property string $cui
 * @property string|null $reg_com
 * @property string $name
 * @property string|null $legal_form
 * @property CompanyStatus|null $status only when read {@see scopeWithStatus()}
 * @property string|null $caen_code
 * @property CaenRevision|null $caen_revision
 * @property int|null $place_name_id
 * @property-read PlaceName|null $place
 * @property string|null $address
 * @property string|null $postal_code
 * @property Carbon|null $registered_at
 * @property Carbon|null $dissolved_at
 * @property string $source
 * @property string|null $raw_object_key
 * @property Carbon|null $first_seen_at
 * @property Carbon|null $missing_since
 */
final class Company extends Model
{
    use HasPlace;

    protected $table = 'ext_companies';

    protected $primaryKey = 'cui';

    protected $keyType = 'string';

    public $incrementing = false;

    /** @var list<string> */
    protected $fillable = [
        'cui', 'reg_com', 'name', 'legal_form',
        'caen_code', 'caen_revision',
        'place_name_id', 'address', 'postal_code',
        'registered_at', 'dissolved_at',
        'source', 'raw_object_key', 'first_seen_at', 'missing_since',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'status' => CompanyStatus::class,
        'caen_revision' => CaenRevision::class,
        'registered_at' => 'date',
        'dissolved_at' => 'date',
        'first_seen_at' => 'datetime',
        'missing_since' => 'datetime',
    ];

    /**
     * Read each company with its standing ({@see CompanyStanding::of()}): a lookup per company read, off a key.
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
