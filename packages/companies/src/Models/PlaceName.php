<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One spelling of a place, as a register writes it, and the SIRUTA codes it resolves to — see the migration
 * that creates `ext_place_names`.
 *
 * @property int $id
 * @property string $county_name
 * @property string $locality_name
 * @property int|null $county_siruta_code
 * @property int|null $locality_siruta_code
 * @property-read TerritorialUnit|null $county
 * @property-read TerritorialUnit|null $locality
 */
final class PlaceName extends Model
{
    protected $table = 'ext_place_names';

    /** @var list<string> */
    protected $fillable = ['county_name', 'locality_name', 'county_siruta_code', 'locality_siruta_code'];

    /** @var array<string, string> */
    protected $casts = [
        'county_siruta_code' => 'integer',
        'locality_siruta_code' => 'integer',
    ];

    /** @return BelongsTo<TerritorialUnit, $this> */
    public function county(): BelongsTo
    {
        return $this->belongsTo(TerritorialUnit::class, 'county_siruta_code', 'siruta_code');
    }

    /** @return BelongsTo<TerritorialUnit, $this> */
    public function locality(): BelongsTo
    {
        return $this->belongsTo(TerritorialUnit::class, 'locality_siruta_code', 'siruta_code');
    }
}
