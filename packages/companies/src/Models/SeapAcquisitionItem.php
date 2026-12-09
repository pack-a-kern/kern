<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One article of a direct acquisition, as e-licitatie lists it — see the migration that creates
 * `ext_seap_acquisition_items`.
 *
 * @property int $id
 * @property string $number
 * @property int $position
 * @property string|null $code
 * @property string|null $name
 * @property string|null $description
 * @property string|null $quantity
 * @property string|null $unit
 * @property int|null $estimated_price_bani
 * @property int|null $closing_price_bani
 * @property string|null $cpv_code
 * @property bool $rejected
 */
final class SeapAcquisitionItem extends Model
{
    protected $table = 'ext_seap_acquisition_items';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'number', 'position', 'code', 'name', 'description', 'quantity', 'unit', 'estimated_price_bani', 'closing_price_bani',
        'cpv_code', 'rejected',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'position' => 'integer',
        'estimated_price_bani' => 'integer',
        'closing_price_bani' => 'integer',
        'rejected' => 'boolean',
    ];
}
