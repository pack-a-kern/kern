<?php

declare(strict_types=1);

namespace Kern\Companies\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A signed public contract, once, with the lots it was signed for — see the migration that keeps a contract once
 * with its lots. Its title is its own only when it was awarded without a call; otherwise its one lot's, or its
 * procedure's ({@see title()}).
 *
 * @property int $id
 * @property string $contract_key
 * @property string $award_notice_no
 * @property string $contract_no
 * @property string|null $procedure_notice_no
 * @property int|null $procedure_id
 * @property int $authority_id
 * @property string|null $title
 * @property string|null $cpv_code
 * @property Carbon|null $contract_date
 * @property Carbon|null $published_at
 * @property int|null $value_bani
 * @property-read SeapParty $authority
 * @property-read SeapProcedure|null $procedure
 * @property-read \Illuminate\Database\Eloquent\Collection<int, SeapContractLot> $lots
 * @property-read SeapCpvCode|null $cpv
 * @property-read \Illuminate\Database\Eloquent\Collection<int, SeapParty> $winners
 */
final class SeapContract extends Model
{
    /** Who won each contract: a row per contract and winning party. */
    public const WINNERS_TABLE = 'ext_seap_contract_winners';

    protected $table = 'ext_seap_contracts';

    /** @var list<string> */
    protected $fillable = [
        'contract_key', 'award_notice_no', 'contract_no', 'procedure_notice_no', 'procedure_id', 'authority_id', 'title',
        'cpv_code', 'notice_type_id', 'procedure_type_id', 'legislation_id', 'award_mode_id', 'contract_type_id',
        'award_criteria_id', 'framework_id', 'contract_date', 'published_at', 'value_bani', 'source_run_id',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'value_bani' => 'integer',
        'contract_date' => 'date',
        'published_at' => 'date',
    ];

    /**
     * The contract's own title, else its lot's when it was signed for one, else its procedure's — the lots with
     * their procedure lots, and the procedure, must be loaded.
     */
    public function title(): ?string
    {
        $lot = $this->lots->count() === 1 ? $this->lots->first()?->procedureLot : null;

        return $this->title ?? $lot->title ?? $this->procedure?->title;
    }

    /**
     * @return BelongsTo<SeapParty, $this>
     */
    public function authority(): BelongsTo
    {
        return $this->belongsTo(SeapParty::class, 'authority_id');
    }

    /**
     * @return BelongsTo<SeapProcedure, $this>
     */
    public function procedure(): BelongsTo
    {
        return $this->belongsTo(SeapProcedure::class, 'procedure_id');
    }

    /**
     * @return HasMany<SeapContractLot, $this>
     */
    public function lots(): HasMany
    {
        return $this->hasMany(SeapContractLot::class, 'contract_id');
    }

    /**
     * @return BelongsTo<SeapCpvCode, $this>
     */
    public function cpv(): BelongsTo
    {
        return $this->belongsTo(SeapCpvCode::class, 'cpv_code');
    }

    /**
     * @return BelongsToMany<SeapParty, $this>
     */
    public function winners(): BelongsToMany
    {
        return $this->belongsToMany(SeapParty::class, self::WINNERS_TABLE, 'contract_id', 'party_id');
    }
}
