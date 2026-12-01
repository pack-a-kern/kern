<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Kern\Companies\Enums\TerritorialKind;

/**
 * A SIRUTA territorial unit — see the migration that creates `ext_siruta`. The SIRUTA code is the key, so
 * this model does not generate one and its key is an integer, not a uuid.
 *
 * @property int $siruta_code
 * @property string $name
 * @property TerritorialKind $kind
 * @property int|null $parent_code
 * @property int|null $county_code
 * @property string|null $county_name
 * @property string|null $county_plate
 * @property string|null $region
 * @property string|null $latitude
 * @property string|null $longitude
 */
final class TerritorialUnit extends Model
{
    protected $table = 'ext_siruta';

    protected $primaryKey = 'siruta_code';

    public $incrementing = false;

    protected $keyType = 'int';

    /** @var list<string> */
    protected $fillable = [
        'siruta_code', 'name', 'kind', 'parent_code', 'county_code', 'county_name',
        'county_plate', 'region', 'latitude', 'longitude',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'siruta_code' => 'integer',
        'kind' => TerritorialKind::class,
        'parent_code' => 'integer',
        'county_code' => 'integer',
    ];

    /** @return BelongsTo<self, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_code', 'siruta_code');
    }

    /** @return HasMany<self, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_code', 'siruta_code');
    }

    /** @return HasMany<Company, $this> */
    public function companies(): HasMany
    {
        return $this->hasMany(Company::class, 'locality_siruta_code', 'siruta_code');
    }
}
