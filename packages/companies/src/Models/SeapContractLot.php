<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A lot a contract was signed for — see the migration that keeps a contract once with its lots. Its value is
 * its own only when the report gave each of the contract's lots its own; otherwise null, the contract's value
 * being the whole of it.
 *
 * @property int $id
 * @property int $contract_id
 * @property string $lot_no
 * @property int|null $procedure_lot_id
 * @property int|null $value_bani
 * @property-read SeapProcedureLot|null $procedureLot
 */
final class SeapContractLot extends Model
{
    protected $table = 'ext_seap_contract_lots';

    public $timestamps = false;

    /** @var list<string> */
    protected $fillable = ['contract_id', 'lot_no', 'procedure_lot_id', 'value_bani'];

    /** @var array<string, string> */
    protected $casts = ['value_bani' => 'integer'];

    /**
     * @return BelongsTo<SeapContract, $this>
     */
    public function contract(): BelongsTo
    {
        return $this->belongsTo(SeapContract::class, 'contract_id');
    }

    /**
     * @return BelongsTo<SeapProcedureLot, $this>
     */
    public function procedureLot(): BelongsTo
    {
        return $this->belongsTo(SeapProcedureLot::class, 'procedure_lot_id');
    }
}
