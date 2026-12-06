<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Model;
use Kern\Companies\Models\Concerns\HasPlace;

/**
 * A legal person in the Ministry of Finance's taxpayer register — a company or a public institution, with
 * where it is — see the migration that creates `ext_payers`. Where it is is its {@see PlaceName}.
 *
 * @property string $cui
 * @property string|null $parent_cui
 * @property string $name
 * @property string|null $unit_kind
 * @property string|null $status_label
 * @property int|null $place_name_id
 * @property-read PlaceName|null $place
 * @property string|null $address
 * @property string|null $postal_code
 * @property string $source_run_id
 */
final class Payer extends Model
{
    use HasPlace;

    protected $table = 'ext_payers';

    protected $primaryKey = 'cui';

    protected $keyType = 'string';

    public $incrementing = false;

    /** @var list<string> */
    protected $fillable = [
        'cui', 'parent_cui', 'name', 'unit_kind', 'status_label', 'place_name_id', 'address',
        'postal_code', 'source_run_id',
    ];
}
