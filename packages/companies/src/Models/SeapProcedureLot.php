<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One lot of a procedure divided into lots — its number, name and estimated value — see the migration that
 * creates `ext_seap_procedure_lots`.
 *
 * @property int $id
 * @property int $procedure_id
 * @property string $lot_no
 * @property string|null $title
 * @property int|null $estimated_value_bani
 */
final class SeapProcedureLot extends Model
{
    protected $table = 'ext_seap_procedure_lots';

    /** @var list<string> */
    protected $fillable = ['procedure_id', 'lot_no', 'title', 'estimated_value_bani', 'source_run_id'];

    /** @var array<string, string> */
    protected $casts = [
        'estimated_value_bani' => 'integer',
    ];

    /**
     * @return BelongsTo<SeapProcedure, $this>
     */
    public function procedure(): BelongsTo
    {
        return $this->belongsTo(SeapProcedure::class, 'procedure_id');
    }
}
