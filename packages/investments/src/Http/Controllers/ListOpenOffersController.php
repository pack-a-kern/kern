<?php

declare(strict_types=1);

namespace Kern\Investments\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Kern\Investments\Config\InvestmentsConfig;
use Kern\Investments\Enums\InstrumentKind;
use Kern\Investments\Http\Views\MarketViews;
use Kern\Investments\Models\FinancialInstrument;

/**
 * `GET v1/investments/offers` — the government bonds a person can subscribe today: those whose order's
 * subscription period has today in it, on the Romanian calendar the orders are written on. Not `ON_OFFER`,
 * which lasts to the issue date, days after the subscriptions close. Market data, the same for everyone.
 *
 * Every one of them, a round being a handful of issues: by currency, then the highest rate first.
 */
final class ListOpenOffersController
{
    public function __invoke(InvestmentsConfig $config): JsonResponse
    {
        $today = Carbon::now($config->bvb->timezone)->toDateString();

        $open = FinancialInstrument::query()
            ->where('kind', InstrumentKind::GOVERNMENT_BOND)
            ->whereDate('offer_starts_on', '<=', $today)
            ->whereDate('offer_ends_on', '>=', $today)
            ->orderBy('currency')
            ->orderByDesc('rate')
            ->orderBy('id')
            ->get();

        return response()->json(['data' => array_map(MarketViews::instrument(...), $open->all())]);
    }
}
