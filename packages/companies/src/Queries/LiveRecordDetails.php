<?php

declare(strict_types=1);

namespace Kern\Companies\Queries;

use Kern\Companies\Models\SeapAcquisitionDetail;
use Kern\Companies\Models\SeapAcquisitionItem;
use Kern\Companies\Models\SeapContract;
use Kern\Companies\Models\SeapDirectAcquisition;
use Kern\Companies\Models\SeapLiveFetch;
use Kern\Companies\Models\SeapNoticeDetail;
use Kern\Companies\Models\SeapNoticeLot;
use Kern\Companies\Sources\Elicitatie\LiveKind;
use Kern\Companies\Sources\Elicitatie\OnRecordOpened;

/**
 * What e-licitatie added to a record, for its page: how its reading stands — `status` (found, not_found, failed,
 * or null when never read), when it was read, whether a read is on its way — and what was kept: a direct
 * acquisition's or notification's facts and articles, or a notice's facts and lots.
 */
final class LiveRecordDetails
{
    /** @return array<string, mixed>|null null for a record e-licitatie is not read for */
    public static function of(SeapContract|SeapDirectAcquisition $row, bool $pending): ?array
    {
        $number = OnRecordOpened::numberOf($row);
        $kind = $number === null ? null : LiveKind::ofNumber($number);

        if ($kind === null) {
            return null;
        }

        $fetch = SeapLiveFetch::query()->where('kind', $kind->value)->where('number', $number)->first();

        return [
            'number' => $number,
            'status' => $fetch?->status,
            'fetched_at' => $fetch?->fetched_at?->toIso8601String(),
            'pending' => $pending,
            ...($kind === LiveKind::AwardNotice ? ['notice' => self::notice($number)] : ['acquisition' => self::acquisition($number)]),
        ];
    }

    /** @return array<string, mixed>|null */
    private static function acquisition(string $number): ?array
    {
        $detail = SeapAcquisitionDetail::query()->with('items')->find($number);

        if ($detail === null) {
            return null;
        }

        return [
            'state' => $detail->state,
            'description' => $detail->description,
            'estimated_value_bani' => $detail->estimated_value_bani,
            'closing_value_bani' => $detail->closing_value_bani,
            'supplier_decided_at' => $detail->supplier_decided_at?->toIso8601String(),
            'authority_decided_at' => $detail->authority_decided_at?->toIso8601String(),
            'delivery_terms' => $detail->delivery_terms,
            'payment_terms' => $detail->payment_terms,
            'eu_fund' => $detail->eu_fund,
            'document_type' => $detail->document_type,
            'contract_date' => $detail->contract_date?->toDateString(),
            'items' => $detail->items->map(static fn (SeapAcquisitionItem $item): array => [
                'code' => $item->code,
                'name' => $item->name,
                'description' => $item->description,
                'quantity' => $item->quantity,
                'unit' => $item->unit,
                'estimated_price_bani' => $item->estimated_price_bani,
                'closing_price_bani' => $item->closing_price_bani,
                'cpv_code' => $item->cpv_code,
                'rejected' => $item->rejected,
            ])->values()->all(),
        ];
    }

    /** @return array<string, mixed>|null */
    private static function notice(string $number): ?array
    {
        $detail = SeapNoticeDetail::query()->with('lots')->find($number);

        if ($detail === null) {
            return null;
        }

        return [
            'notice_state' => $detail->notice_state,
            'procedure_state' => $detail->procedure_state,
            'description' => $detail->description,
            'reference_no' => $detail->reference_no,
            'legislation' => $detail->legislation,
            'authority_type' => $detail->authority_type,
            'main_activity' => $detail->main_activity,
            'ted_no' => $detail->ted_no,
            'previous_ted_no' => $detail->previous_ted_no,
            'lots' => $detail->lots
                ->sortBy(static fn (SeapNoticeLot $lot): string => str_pad($lot->lot_no, 16, '0', STR_PAD_LEFT))
                ->map(static fn (SeapNoticeLot $lot): array => [
                    'lot_no' => $lot->lot_no,
                    'title' => $lot->title,
                    'description' => $lot->description,
                    'location' => $lot->location,
                    'duration_months' => $lot->duration_months,
                    'award_criterion' => $lot->award_criterion,
                    'financing' => $lot->financing,
                    'estimated_value_minor' => $lot->estimated_value_minor,
                    'currency' => $lot->currency,
                    'status' => $lot->status,
                    'cancellation_reason' => $lot->cancellation_reason,
                    'cancelled_at' => $lot->cancelled_at?->toDateString(),
                ])->values()->all(),
        ];
    }
}
