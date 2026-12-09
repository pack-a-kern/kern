<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Kern\Companies\Enums\CaenRevision;
use Kern\Companies\Enums\CompanyStatus;
use Kern\Companies\Ingestion\CompanyStandings;
use Kern\Companies\Models\Concerns\HasPlace;

/**
 * A Romanian company's public identity — see the migration that creates `ext_companies`. Keyed
 * by CUI. Its standing is stored, written by {@see CompanyStandings} from ONRC's states and ANAF's word.
 *
 * @property string $cui
 * @property string|null $reg_com
 * @property string $name
 * @property string|null $legal_form
 * @property CompanyStatus|null $status null until first written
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
}
