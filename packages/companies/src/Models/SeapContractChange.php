<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An amendment to a public contract — see the migration that creates `ext_seap_contract_changes`.
 *
 * @property int $id
 * @property string $award_notice_no
 * @property string $contract_no
 * @property string $description
 * @property int|null $value_before_minor  hundredths of the change's currency (not always lei)
 * @property int|null $value_after_minor
 * @property int|null $currency_id
 * @property Carbon|null $published_at
 * @property-read SeapTerm|null $currency
 */
final class SeapContractChange extends Model
{
    protected $table = 'ext_seap_contract_changes';

    /** @var array<string, string> */
    protected $casts = [
        'value_before_minor' => 'integer',
        'value_after_minor' => 'integer',
        'contract_date' => 'date',
        'published_at' => 'date',
    ];

    /**
     * @return BelongsTo<SeapTerm, $this>
     */
    public function currency(): BelongsTo
    {
        return $this->belongsTo(SeapTerm::class, 'currency_id');
    }
}
