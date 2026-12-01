<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Kern\Companies\Enums\CaenRevision;
use Kern\Companies\Enums\CompanyStatus;

/**
 * A Romanian company's public identity and standing — see the migration that creates `ext_companies`.
 *
 * @property string $id
 * @property string $cui
 * @property string|null $reg_com
 * @property string $name
 * @property string|null $legal_form
 * @property CompanyStatus $status
 * @property string|null $status_label
 * @property Carbon|null $status_as_of
 * @property string|null $caen_code
 * @property CaenRevision|null $caen_revision
 * @property int|null $county_siruta_code
 * @property int|null $locality_siruta_code
 * @property string|null $county_name
 * @property string|null $locality_name
 * @property string|null $address
 * @property string|null $postal_code
 * @property Carbon|null $registered_at
 * @property Carbon|null $dissolved_at
 * @property string $source
 * @property string|null $raw_object_key
 * @property Carbon|null $first_seen_at
 * @property Carbon|null $last_seen_at
 */
final class Company extends Model
{
    use HasUuids;

    protected $table = 'ext_companies';

    /** @var list<string> */
    protected $fillable = [
        'cui', 'reg_com', 'name', 'legal_form',
        'status', 'status_label', 'status_as_of',
        'caen_code', 'caen_revision',
        'county_siruta_code', 'locality_siruta_code', 'county_name', 'locality_name', 'address', 'postal_code',
        'registered_at', 'dissolved_at',
        'source', 'raw_object_key', 'first_seen_at', 'last_seen_at',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'status' => CompanyStatus::class,
        'status_as_of' => 'datetime',
        'caen_revision' => CaenRevision::class,
        'county_siruta_code' => 'integer',
        'locality_siruta_code' => 'integer',
        'registered_at' => 'date',
        'dissolved_at' => 'date',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    /** The locality the company sits in, where its SIRUTA code resolved. @return BelongsTo<TerritorialUnit, $this> */
    public function locality(): BelongsTo
    {
        return $this->belongsTo(TerritorialUnit::class, 'locality_siruta_code', 'siruta_code');
    }

    /** The county the company sits in. @return BelongsTo<TerritorialUnit, $this> */
    public function county(): BelongsTo
    {
        return $this->belongsTo(TerritorialUnit::class, 'county_siruta_code', 'siruta_code');
    }
}
