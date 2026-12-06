<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Model;
use Kern\Companies\Models\Concerns\HasPlace;

/**
 * An authority or a winner in SEAP's reports — see the migration that creates `ext_seap_parties`. A Romanian
 * party carries its CUI (by which it meets the companies register), a foreign one its own code as written. Its
 * place is its register's, by that CUI ({@see \Kern\Companies\Reference\PlaceNames::placeParties()}).
 *
 * @property int $id
 * @property string $party_key
 * @property string|null $cui
 * @property string|null $foreign_code
 * @property string $name
 * @property int|null $place_name_id
 * @property-read PlaceName|null $place
 */
final class SeapParty extends Model
{
    use HasPlace;

    protected $table = 'ext_seap_parties';

    /** @var list<string> */
    protected $fillable = ['party_key', 'cui', 'foreign_code', 'name'];
}
