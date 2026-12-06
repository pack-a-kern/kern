<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * What an authority put out to tender, one initiation notice — see the migration that creates
 * `ext_seap_procedures`.
 *
 * @property int $id
 * @property string $notice_no
 * @property int $authority_id
 * @property string|null $title
 * @property string|null $cpv_code
 * @property int|null $estimated_value_bani
 * @property Carbon|null $published_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, SeapProcedureLot> $lots
 */
final class SeapProcedure extends Model
{
    protected $table = 'ext_seap_procedures';

    /** @var list<string> */
    protected $fillable = [
        'notice_no', 'authority_id', 'title', 'cpv_code', 'notice_type_id', 'procedure_type_id', 'status_id',
        'contract_type_id', 'award_mode_id', 'sent_to_joue', 'has_lots', 'estimated_value_bani', 'currency_id',
        'published_at', 'source_run_id',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'sent_to_joue' => 'boolean',
        'has_lots' => 'boolean',
        'estimated_value_bani' => 'integer',
        'published_at' => 'date',
    ];

    /**
     * @return BelongsTo<SeapParty, $this>
     */
    public function authority(): BelongsTo
    {
        return $this->belongsTo(SeapParty::class, 'authority_id');
    }

    /**
     * @return HasMany<SeapProcedureLot, $this>
     */
    public function lots(): HasMany
    {
        return $this->hasMany(SeapProcedureLot::class, 'procedure_id');
    }
}
