<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * What e-licitatie adds to a direct acquisition (`DA…`) or a notified direct award (`DAN…`) — see the migration
 * that creates `ext_seap_acquisition_details`. Keyed by the SEAP number.
 *
 * @property string $number
 * @property int $external_id
 * @property string|null $state
 * @property string|null $description
 * @property int|null $estimated_value_bani
 * @property int|null $closing_value_bani
 * @property Carbon|null $supplier_decided_at
 * @property Carbon|null $authority_decided_at
 * @property string|null $delivery_terms
 * @property string|null $payment_terms
 * @property string|null $eu_fund
 * @property string|null $document_type
 * @property Carbon|null $contract_date
 */
final class SeapAcquisitionDetail extends Model
{
    protected $table = 'ext_seap_acquisition_details';

    protected $primaryKey = 'number';

    public $incrementing = false;

    protected $keyType = 'string';

    /** @var list<string> */
    protected $fillable = [
        'number', 'external_id', 'state', 'description', 'estimated_value_bani', 'closing_value_bani', 'supplier_decided_at',
        'authority_decided_at', 'delivery_terms', 'payment_terms', 'eu_fund', 'document_type', 'contract_date',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'external_id' => 'integer',
        'estimated_value_bani' => 'integer',
        'closing_value_bani' => 'integer',
        'supplier_decided_at' => 'datetime',
        'authority_decided_at' => 'datetime',
        'contract_date' => 'date',
    ];

    /**
     * @return HasMany<SeapAcquisitionItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(SeapAcquisitionItem::class, 'number')->orderBy('position');
    }
}
