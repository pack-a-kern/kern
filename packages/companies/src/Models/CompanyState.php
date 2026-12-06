<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Model;
use Kern\Companies\Enums\CompanyStatus;

/**
 * One of ONRC's state codes (`N_STARE_FIRMA`) — see the migration that creates `ext_company_states`: the
 * register's phrase, the standing it reduces to, and whether it is a state of the company or a mention.
 *
 * @property int $code
 * @property string $label
 * @property CompanyStatus $status
 * @property bool $main
 */
final class CompanyState extends Model
{
    protected $table = 'ext_company_states';

    protected $primaryKey = 'code';

    public $incrementing = false;

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = ['code', 'label', 'status', 'main'];

    /** @var array<string, string> */
    protected $casts = [
        'code' => 'integer',
        'status' => CompanyStatus::class,
        'main' => 'boolean',
    ];
}
