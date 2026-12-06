<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One state a company holds in the register (`OD_STARE_FIRMA`) — see the migration that creates
 * `ext_company_state_codes`. Joins to the company by `reg_com`, to its meaning by `code`.
 *
 * @property string $reg_com
 * @property int $code
 */
final class CompanyStateCode extends Model
{
    protected $table = 'ext_company_state_codes';

    public $incrementing = false;

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = ['reg_com', 'code'];

    /** @var array<string, string> */
    protected $casts = ['code' => 'integer'];
}
