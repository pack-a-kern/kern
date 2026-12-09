<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What e-licitatie adds to an award notice (`CAN…`), shared by every contract it announced — see the migration
 * that creates `ext_seap_notice_details`. Keyed by the notice's number.
 *
 * @property string $number
 * @property int $external_id
 * @property string|null $notice_state
 * @property string|null $procedure_state
 * @property string|null $description
 * @property string|null $reference_no
 * @property string|null $legislation
 * @property string|null $authority_type
 * @property string|null $main_activity
 * @property string|null $ted_no
 * @property string|null $previous_ted_no
 */
final class SeapNoticeDetail extends Model
{
    protected $table = 'ext_seap_notice_details';

    protected $primaryKey = 'number';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'number', 'external_id', 'notice_state', 'procedure_state', 'description', 'reference_no', 'legislation',
        'authority_type', 'main_activity', 'ted_no', 'previous_ted_no',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'external_id' => 'integer',
    ];

    /**
     * @return HasMany<SeapNoticeLot, $this>
     */
    public function lots(): HasMany
    {
        return $this->hasMany(SeapNoticeLot::class, 'number');
    }
}
