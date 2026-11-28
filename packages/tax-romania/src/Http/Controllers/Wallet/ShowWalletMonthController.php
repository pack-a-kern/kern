<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Http\Controllers\Wallet;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Kern\TaxRomania\Wallet\Queries\WalletReports;

/**
 * `GET .../wallet/reports/month` — one month read whole: what came in, what went out, with whom, and
 * on what.
 *
 * The month defaults to the current one, because that is the question people open this on; it is
 * validated to `YYYY-MM` rather than taken on trust, so a hand-edited parameter cannot reach the
 * query as anything but a month. The taxpayer is never a parameter — it comes from the tenant context
 * inside {@see WalletReports}, exactly as the year report does.
 */
final class ShowWalletMonthController
{
    public function __invoke(Request $request, string $subject, WalletReports $reports): JsonResponse
    {
        // `date_format` rather than a bare `\d{4}-\d{2}` regex: the regex passed impossible months such
        // as `2026-13`, which then threw inside the date parser and surfaced as a 500. `date_format:Y-m`
        // round-trips the value, so only a real year-month reaches the query — anything else is a 422.
        $validated = $request->validate([
            'month' => ['sometimes', 'string', 'date_format:Y-m'],
        ]);

        $month = is_string($validated['month'] ?? null)
            ? $validated['month']
            : Carbon::now('UTC')->format('Y-m');

        return response()->json($reports->month($month));
    }
}
