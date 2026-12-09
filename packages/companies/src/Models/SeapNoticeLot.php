<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One lot of an award notice's procedure as e-licitatie lists it, awarded or cancelled — see the migration that
 * creates `ext_seap_notice_lots`.
 *
 * @property int $id
 * @property string $number
 * @property string $lot_no
 * @property string|null $title
 * @property string|null $description
 * @property string|null $location
 * @property int|null $duration_months
 * @property string|null $award_criterion
 * @property string|null $financing
 * @property int|null $estimated_value_minor
 * @property string|null $currency
 * @property string|null $status
 * @property string|null $cancellation_reason
 * @property Carbon|null $cancelled_at
 */
final class SeapNoticeLot extends Model
{
    protected $table = 'ext_seap_notice_lots';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = [
        'number', 'lot_no', 'title', 'description', 'location', 'duration_months', 'award_criterion', 'financing',
        'estimated_value_minor', 'currency', 'status', 'cancellation_reason', 'cancelled_at',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'duration_months' => 'integer',
        'estimated_value_minor' => 'integer',
        'cancelled_at' => 'date',
    ];
}
