<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A company's procurement roll-up — see the migration that creates `ext_company_procurement_stats`. Keyed
 * by CUI, so this model does not generate an id.
 *
 * @property string $cui
 * @property int $contracts_count
 * @property int $total_value_bani
 * @property Carbon|null $first_finalized_at
 * @property Carbon|null $last_finalized_at
 */
final class CompanyProcurementStat extends Model
{
    protected $table = 'ext_company_procurement_stats';

    protected $primaryKey = 'cui';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = ['cui', 'contracts_count', 'total_value_bani', 'first_finalized_at', 'last_finalized_at'];

    /** @var array<string, string> */
    protected $casts = [
        'contracts_count' => 'integer',
        'total_value_bani' => 'integer',
        'first_finalized_at' => 'datetime',
        'last_finalized_at' => 'datetime',
    ];
}
