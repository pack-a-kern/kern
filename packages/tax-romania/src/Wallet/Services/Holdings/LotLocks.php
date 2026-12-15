<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Wallet\Services\Holdings;

use Kern\TaxRomania\Wallet\Enums\HoldingRefusal;
use Kern\TaxRomania\Wallet\Models\InvestmentLot;
use Kern\TaxRomania\Wallet\Models\InvestmentLotPayout;

/**
 * Which purchases can no longer be edited, and why: those something was computed from. A lot sold made a
 * gain and what was withheld on it; a lot credited a payout was paid by its units; a lot held on the day of
 * a sale from its account was counted in the average cost of the units sold (art. 97 (8^2)), whichever lot
 * the units came from. Each of those is written, and an edit does not rewrite them — so it is refused.
 *
 * Two queries for any number of lots. Tenant-scoped through `InvestmentLot` and `InvestmentLotPayout`.
 */
final readonly class LotLocks
{
    /**
     * @param list<InvestmentLot> $lots
     * @return array<string, HoldingRefusal> by lot id; a lot free to edit is not among them
     */
    public function of(array $lots): array
    {
        if ($lots === []) {
            return [];
        }

        $credited = array_flip(array_map(
            static fn (mixed $id): string => is_scalar($id) ? (string) $id : '',
            InvestmentLotPayout::query()
                ->whereIn('lot_id', array_map(static fn (InvestmentLot $lot): string => $lot->id, $lots))
                ->distinct()
                ->pluck('lot_id')
                ->all(),
        ));
        $lastSales = $this->lastSales($lots);
        $locks = [];

        foreach ($lots as $lot) {
            $lastSale = $lastSales[self::key($lot)] ?? null;
            $lock = match (true) {
                $lot->sold_on !== null => HoldingRefusal::LOT_SOLD,
                isset($credited[$lot->id]) => HoldingRefusal::LOT_CREDITED,
                $lastSale !== null && $lastSale >= $lot->bought_on->toDateString() => HoldingRefusal::LOT_COUNTED_IN_A_SALE,
                default => null,
            };

            if ($lock !== null) {
                $locks[$lot->id] = $lock;
            }
        }

        return $locks;
    }

    /** The day of the latest sale from this lot's account of its instrument, `Y-m-d`, or null when there is none. */
    public function lastSale(InvestmentLot $lot): ?string
    {
        return $this->lastSales([$lot])[self::key($lot)] ?? null;
    }

    /**
     * @param non-empty-list<InvestmentLot> $lots
     * @return array<string, string> the latest sale's day, by account and instrument
     */
    private function lastSales(array $lots): array
    {
        $rows = InvestmentLot::query()
            ->whereNotNull('sold_on')
            ->whereIn('financial_account_id', array_values(array_unique(array_map(static fn (InvestmentLot $lot): string => $lot->financial_account_id, $lots))))
            ->whereIn('instrument_id', array_values(array_unique(array_map(static fn (InvestmentLot $lot): string => $lot->instrument_id, $lots))))
            ->groupBy('financial_account_id', 'instrument_id')
            ->selectRaw('financial_account_id, instrument_id, max(sold_on) AS last_sold_on')
            ->toBase()
            ->get();
        $days = [];

        foreach ($rows as $row) {
            $day = property_exists($row, 'last_sold_on') && is_string($row->last_sold_on) ? $row->last_sold_on : null;
            $account = property_exists($row, 'financial_account_id') && is_string($row->financial_account_id) ? $row->financial_account_id : '';
            $instrument = property_exists($row, 'instrument_id') && is_string($row->instrument_id) ? $row->instrument_id : '';

            if ($day !== null) {
                // A date column reads back `Y-m-d` on PostgreSQL and with a time on SQLite: the day is its first ten.
                $days["{$account}|{$instrument}"] = substr($day, 0, 10);
            }
        }

        return $days;
    }

    private static function key(InvestmentLot $lot): string
    {
        return "{$lot->financial_account_id}|{$lot->instrument_id}";
    }
}
