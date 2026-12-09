<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Elicitatie;

use Illuminate\Support\Carbon;
use Kern\Companies\Models\SeapAcquisitionDetail;
use Kern\Companies\Models\SeapAcquisitionItem;
use Kern\Companies\Models\SeapNoticeDetail;
use Kern\Companies\Models\SeapNoticeLot;

/**
 * Writes what a read kept, whole: the record's row and its articles or lots replace what an earlier read wrote, in
 * one transaction, so a page never shows half of two reads and a fact e-licitatie no longer gives is not left over.
 */
final readonly class DetailWriter
{
    private const ACQUISITION = [
        'external_id', 'state', 'description', 'estimated_value_bani', 'closing_value_bani', 'supplier_decided_at',
        'authority_decided_at', 'delivery_terms', 'payment_terms', 'eu_fund', 'document_type', 'contract_date',
    ];

    private const NOTICE = [
        'external_id', 'notice_state', 'procedure_state', 'description', 'reference_no', 'legislation', 'authority_type',
        'main_activity', 'ted_no', 'previous_ted_no',
    ];

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array<string, mixed>>  $items
     */
    public function acquisition(string $number, array $row, array $items): void
    {
        $connection = (new SeapAcquisitionDetail())->getConnection();

        $connection->transaction(static function () use ($number, $row, $items): void {
            SeapAcquisitionDetail::query()->upsert([self::row($number, $row, self::ACQUISITION)], ['number'], [...self::ACQUISITION, 'updated_at']);
            SeapAcquisitionItem::query()->where('number', $number)->delete();

            foreach (array_chunk($items, 500) as $chunk) {
                SeapAcquisitionItem::query()->insert($chunk);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<array<string, mixed>>  $lots
     */
    public function notice(string $number, array $row, array $lots): void
    {
        $connection = (new SeapNoticeDetail())->getConnection();

        $connection->transaction(static function () use ($number, $row, $lots): void {
            SeapNoticeDetail::query()->upsert([self::row($number, $row, self::NOTICE)], ['number'], [...self::NOTICE, 'updated_at']);
            SeapNoticeLot::query()->where('number', $number)->delete();

            foreach (array_chunk($lots, 500) as $chunk) {
                SeapNoticeLot::query()->insert($chunk);
            }
        });
    }

    /**
     * Every column, the ones the read did not give null.
     *
     * @param  array<string, mixed>  $row
     * @param  list<string>  $columns
     * @return array<string, mixed>
     */
    private static function row(string $number, array $row, array $columns): array
    {
        $now = Carbon::now();
        $full = ['number' => $number];

        foreach ($columns as $column) {
            $full[$column] = $row[$column] ?? null;
        }

        return $full + ['created_at' => $now, 'updated_at' => $now];
    }
}
