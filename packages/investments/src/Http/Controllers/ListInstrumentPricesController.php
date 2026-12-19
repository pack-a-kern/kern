<?php

declare(strict_types=1);

namespace Kern\Investments\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Kern\Investments\Config\InvestmentsConfig;
use Kern\Investments\Http\Views\MarketViews;
use Kern\Investments\Models\FinancialInstrument;
use Kern\Investments\Models\InstrumentPrice;

/**
 * `GET /api/v1/investments/instruments/{id}/prices?months=…` — the price each day closed at, over the last
 * so many months to today, oldest first; `?days=…` instead — every price kept over the last so many days,
 * each hour's where the instrument is priced by the hour. The span is bounded by configuration, so one
 * answer is never the whole history at once.
 */
final class ListInstrumentPricesController
{
    public function __invoke(Request $request, string $instrument, InvestmentsConfig $config): JsonResponse
    {
        $asked = $request->validate([
            // Bounded before any date is worked out from them: a number past the span cannot wrap the clock.
            'months' => ['required_without:days', 'prohibits:days', 'integer', 'min:1', 'max:' . intdiv($config->api->maxSpanDays, 28)],
            'days' => ['required_without:months', 'integer', 'min:1', 'max:' . $config->api->maxSpanDays],
        ]);
        $hourly = isset($asked['days']);
        // The application's clock, as the import's.
        $now = Carbon::now('UTC');
        $from = $hourly ? $now->copy()->subDays((int) $asked['days']) : Carbon::today('UTC')->subMonthsNoOverflow((int) $asked['months']);

        if ($from->diffInDays($now) > $config->api->maxSpanDays) {
            throw ValidationException::withMessages([$hourly ? 'days' : 'months' => "The span may be {$config->api->maxSpanDays} days at most."]);
        }

        $found = FinancialInstrument::query()->findOrFail($instrument);
        $prices = InstrumentPrice::query()
            ->where('instrument_id', $found->id)
            // To the end of today: a day is stored with its midnight on one database, alone on the other.
            ->where('trading_date', '>=', $from->format('Y-m-d'))
            ->where('trading_date', '<', $now->copy()->addDay()->format('Y-m-d'));

        return response()->json([
            'data' => ($hourly ? $prices->where('priced_at', '>=', $from) : $prices->dailyCloses($from->format('Y-m-d')))
                ->orderBy('trading_date')
                ->orderBy('trading_hour')
                ->get()
                ->map(MarketViews::price(...))
                ->all(),
        ]);
    }
}
