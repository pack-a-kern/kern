<?php

declare(strict_types=1);

namespace Kern\Companies\Queries;

use Illuminate\Support\Carbon;
use Kern\Companies\Models\SeapContract;
use Kern\Companies\Models\SeapDirectAcquisition;
use Kern\Companies\Models\SeapParty;

/**
 * One thing bought in public procurement, read the same whichever way it was bought (ADR 0032): a contract
 * signed after a procedure, or a direct acquisition. `number` is the award notice and contract number, or the
 * acquisition's own; a contract won jointly has several winners, and one signed for several lots names them.
 */
final readonly class ProcurementRecord
{
    public const CONTRACT = 'contract';

    public const DIRECT_ACQUISITION = 'direct_acquisition';

    /**
     * @param  list<SeapParty>  $winners
     */
    public function __construct(
        public string $kind,
        public int $id,
        public string $number,
        public ?string $title,
        public ?string $cpvCode,
        public ?string $cpvLabel,
        public SeapParty $authority,
        public array $winners,
        public ?int $valueBani,
        public ?Carbon $date,
        /** Over the checked limit and corrected by nothing: shown, never summed. */
        public bool $valueSuspect = false,
        /** The lots a contract was signed for; none for a direct acquisition or a procedure not divided. */
        public int $lotCount = 0,
    ) {
    }

    public static function ofContract(SeapContract $contract): self
    {
        return new self(
            kind: self::CONTRACT,
            id: $contract->id,
            number: implode('/', array_filter([$contract->award_notice_no, $contract->contract_no], static fn (string $part): bool => $part !== '')),
            title: $contract->title(),
            cpvCode: $contract->cpv_code,
            cpvLabel: $contract->cpv?->label,
            authority: $contract->authority,
            winners: array_values($contract->winners->all()),
            valueBani: $contract->value_bani,
            date: $contract->contract_date,
            lotCount: $contract->lots->count(),
        );
    }

    public static function ofAcquisition(SeapDirectAcquisition $acquisition): self
    {
        return new self(
            kind: self::DIRECT_ACQUISITION,
            id: $acquisition->id,
            number: $acquisition->number,
            title: $acquisition->title,
            cpvCode: $acquisition->cpv_code,
            cpvLabel: $acquisition->cpv?->label,
            authority: $acquisition->authority,
            winners: $acquisition->supplier === null ? [] : [$acquisition->supplier],
            valueBani: $acquisition->value_bani,
            date: $acquisition->finalized_at,
            valueSuspect: $acquisition->value_suspect,
        );
    }
}
