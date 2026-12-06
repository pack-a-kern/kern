<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One authorised activity of a company — see the migration that creates `ext_company_caen`. Joins to the
 * company by `reg_com`. Its key is the whole row (registration number, CAEN, edition) — no id of its own.
 *
 * @property string $reg_com
 * @property string $caen_code
 * @property string $caen_version
 */
final class CompanyCaen extends Model
{
    protected $table = 'ext_company_caen';

    public $incrementing = false;

    /** @var list<string> */
    protected $fillable = ['reg_com', 'caen_code', 'caen_version', 'source'];

    public $timestamps = true;
}
