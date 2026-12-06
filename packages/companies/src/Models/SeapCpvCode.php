<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A CPV code and its label as SEAP's reports write them (`45453000-7`) — see the migration that creates
 * `ext_seap_cpv_codes`.
 *
 * @property string $code
 * @property string $label
 */
final class SeapCpvCode extends Model
{
    protected $table = 'ext_seap_cpv_codes';

    protected $primaryKey = 'code';

    public $incrementing = false;

    protected $keyType = 'string';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = ['code', 'label'];
}
