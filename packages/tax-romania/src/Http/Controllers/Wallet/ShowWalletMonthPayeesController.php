<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Http\Controllers\Wallet;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Kern\TaxRomania\Wallet\Queries\WalletReports;

/**
 * `GET .../wallet/reports/month/payees` — one page of a month's counterparties, in one currency and
 * direction, for the table under the month report.
 *
 * Paged rather than returned whole: a month can hold thousands of parties, and the point of this
 * endpoint is that the request costs the page, not the month. Every input is validated rather than
 * trusted — the month to `YYYY-MM`, the currency to three letters, the direction to one of two words —
 * so a hand-edited parameter reaches the query only as the shape it expects. The taxpayer is never a
 * parameter; it comes from the tenant context inside {@see WalletReports}.
 */
final class ShowWalletMonthPayeesController
{
    public function __invoke(Request $request, string $subject, WalletReports $reports): JsonResponse
    {
        // `date_format` rather than a bare `\d{4}-\d{2}` regex: the regex passed impossible months such
        // as `2026-13`, which then threw inside the date parser and surfaced as a 500. `date_format:Y-m`
        // round-trips the value, so only a real year-month reaches the query — anything else is a 422.
        // `page` is bounded as well, so a client cannot ask for an absurd offset the database must sort.
        $validated = $request->validate([
            'month' => ['sometimes', 'string', 'date_format:Y-m'],
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
            'direction' => ['sometimes', 'in:in,out'],
            'page' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        $month = is_string($validated['month'] ?? null)
            ? $validated['month']
            : Carbon::now('UTC')->format('Y-m');

        // Query parameters arrive as strings even when the rules prove them numeric, so the paging
        // values are cast rather than read as-is; the query clamps them to a sane page and size.
        return response()->json($reports->monthPayees(
            $month,
            $validated['currency'],
            is_string($validated['direction'] ?? null) ? $validated['direction'] : 'out',
            (int) ($validated['page'] ?? 0),
            (int) ($validated['per_page'] ?? 10),
        ));
    }
}
