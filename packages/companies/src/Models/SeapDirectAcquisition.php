<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A direct purchase or direct-award notification — see the migration that creates
 * `ext_seap_direct_acquisitions`.
 *
 * @property int $id
 * @property string $number
 * @property int $authority_id
 * @property int|null $supplier_id
 * @property string|null $title
 * @property string|null $cpv_code
 * @property bool|null $eu_funded
 * @property int|null $value_bani
 * @property Carbon|null $published_at
 * @property Carbon|null $finalized_at
 * @property int|null $superseded_by_id  the notice that corrects this one's value, when one does
 * @property bool $value_suspect  over the checked limit and corrected by nothing: shown, never summed
 * @property-read SeapParty $authority
 * @property-read SeapParty|null $supplier
 * @property-read SeapCpvCode|null $cpv
 * @property-read SeapDirectAcquisition|null $supersededBy
 */
final class SeapDirectAcquisition extends Model
{
    protected $table = 'ext_seap_direct_acquisitions';

    /** @var list<string> */
    protected $fillable = [
        'number', 'authority_id', 'supplier_id', 'title', 'cpv_code', 'contract_type_id', 'eu_funded',
        'programme_id', 'value_bani', 'published_at', 'finalized_at', 'source_run_id',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'eu_funded' => 'boolean',
        'value_bani' => 'integer',
        'value_suspect' => 'boolean',
        'published_at' => 'date',
        'finalized_at' => 'date',
    ];

    /**
     * @return BelongsTo<SeapParty, $this>
     */
    public function authority(): BelongsTo
    {
        return $this->belongsTo(SeapParty::class, 'authority_id');
    }

    /**
     * @return BelongsTo<SeapParty, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(SeapParty::class, 'supplier_id');
    }

    /**
     * @return BelongsTo<SeapCpvCode, $this>
     */
    public function cpv(): BelongsTo
    {
        return $this->belongsTo(SeapCpvCode::class, 'cpv_code');
    }

    /**
     * @return BelongsTo<SeapDirectAcquisition, $this>
     */
    public function supersededBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'superseded_by_id');
    }
}
