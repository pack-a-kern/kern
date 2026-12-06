<?php

declare(strict_types=1);

namespace Kern\Companies\Http;

use Kern\Companies\Models\PlaceName;
use Kern\Companies\Models\SeapContract;
use Kern\Companies\Models\SeapContractChange;
use Kern\Companies\Models\SeapContractLot;
use Kern\Companies\Models\SeapParty;
use Kern\Companies\Models\TerritorialUnit;
use Kern\Companies\Queries\ProcurementRecord;
use Kern\Companies\Queries\ProcurementRecordDetail;
use Kern\Companies\Queries\ProcurementTop;

/**
 * How procurement is answered over HTTP — one shape for a record wherever it is listed (a company's profile,
 * a search, an authority's purchases), for a party with where it is, and for a ranked authority, supplier,
 * CPV code or locality.
 */
final class ProcurementRecordJson
{
    /**
     * @return array<string, mixed>
     */
    public static function of(ProcurementRecord $record): array
    {
        return [
            'kind' => $record->kind,
            'id' => $record->id,
            'number' => $record->number,
            'title' => $record->title,
            'cpv_code' => $record->cpvCode,
            'cpv_label' => $record->cpvLabel,
            'authority' => self::party($record->authority),
            'winners' => array_map(self::party(...), $record->winners),
            'value_bani' => $record->valueBani,
            'value_suspect' => $record->valueSuspect,
            'lot_count' => $record->lotCount,
            'date' => $record->date?->toDateString(),
        ];
    }

    /**
     * A record in full: the listed shape, SEAP's terms, and what only the full record holds.
     *
     * @return array<string, mixed>
     */
    public static function detail(ProcurementRecordDetail $detail): array
    {
        $row = $detail->row;
        $own = $row instanceof SeapContract
            ? [
                'award_notice_no' => $row->award_notice_no,
                'contract_no' => $row->contract_no,
                'published_at' => $row->published_at?->toDateString(),
                'procedure' => $row->procedure === null ? null : [
                    'notice_no' => $row->procedure->notice_no,
                    'title' => $row->procedure->title,
                    'estimated_value_bani' => $row->procedure->estimated_value_bani,
                    'published_at' => $row->procedure->published_at?->toDateString(),
                ],
                // A lot's own value only when each lot had one; else the contract's value is the whole of it.
                'lots' => array_map(static fn (SeapContractLot $lot): array => [
                    'lot_no' => $lot->lot_no,
                    'title' => $lot->procedureLot?->title,
                    'value_bani' => $lot->value_bani,
                    'estimated_value_bani' => $lot->procedureLot?->estimated_value_bani,
                ], $row->lots->sortBy(static fn (SeapContractLot $lot): string => str_pad($lot->lot_no, 16, '0', STR_PAD_LEFT))->values()->all()),
                'changes' => array_map(static fn (SeapContractChange $change): array => [
                    'description' => $change->description,
                    // Hundredths of `currency` (EUR, USD or RON), not always bani.
                    'value_before_minor' => $change->value_before_minor,
                    'value_after_minor' => $change->value_after_minor,
                    'currency' => $change->currency?->label,
                    'published_at' => $change->published_at?->toDateString(),
                ], $detail->changes),
            ]
            : [
                'eu_funded' => $row->eu_funded,
                'published_at' => $row->published_at?->toDateString(),
                'superseded_by' => $row->supersededBy === null ? null : [
                    'kind' => ProcurementRecord::DIRECT_ACQUISITION,
                    'id' => $row->supersededBy->id,
                    'number' => $row->supersededBy->number,
                ],
            ];

        return [...self::of($detail->record), 'terms' => $detail->terms, ...$own];
    }

    /**
     * @return array<string, mixed>
     */
    public static function top(ProcurementTop $top): array
    {
        return [
            'key' => $top->key,
            'name' => $top->name,
            'party' => $top->party === null ? null : self::party($top->party),
            'count' => $top->count,
            'value_bani' => $top->valueBani,
            'by_kind' => $top->byKind,
            'by_type' => $top->byType,
        ];
    }

    /**
     * A party and where it is — its county and locality by SIRUTA, when its register places it.
     *
     * @return array<string, mixed>
     */
    private static function party(SeapParty $party): array
    {
        $place = $party->relationLoaded('place') ? $party->place : null;

        return [
            'cui' => $party->cui,
            'foreign_code' => $party->foreign_code,
            'name' => $party->name,
            'county' => self::unit($place, 'county'),
            'locality' => self::unit($place, 'locality'),
        ];
    }

    /** @return array{siruta_code: int, name: string}|null */
    private static function unit(?PlaceName $place, string $level): ?array
    {
        $unit = $place?->relationLoaded($level) ? $place->getRelation($level) : null;

        return $unit instanceof TerritorialUnit ? ['siruta_code' => $unit->siruta_code, 'name' => $unit->name] : null;
    }
}
