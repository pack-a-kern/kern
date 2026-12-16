<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Wallet\Services;

use Illuminate\Support\Facades\DB;
use Kern\TaxRomania\Wallet\Models\FinancialTransaction;

/**
 * What an account holds over time, for a decision that changes it from a day on.
 *
 * A move takes its money out of every balance from its day on ({@see \Kern\TaxRomania\Wallet\Actions\MoveMoney});
 * a holding deleted takes its payouts with it ({@see \Kern\TaxRomania\Wallet\Actions\DeleteHolding}). Both
 * must leave no day below nought, so both ask the same question: the least the account holds at the end of
 * any day from a given one on.
 */
final readonly class AccountBalances
{
    /**
     * The least the account holds, in one currency, at the end of any day from `$day` on — as it would be
     * without `$excluding`. Day by day, as every balance here is read: the order of one day's movements is
     * not known. Tenant-scoped like every read of transactions.
     *
     * @param  list<string>  $excluding  rows about to go, left out of the reckoning
     */
    public static function lowestFrom(string $accountId, string $currency, string $day, array $excluding = []): int
    {
        // A sum per day, read in PHP: the column is a date in one database and a datetime string in the
        // other, so the day is the first ten characters of whichever came back.
        $days = FinancialTransaction::query()
            ->where('account_id', $accountId)
            ->where('currency_code', $currency)
            ->when($excluding !== [], static fn ($query) => $query->whereNotIn('id', $excluding))
            ->toBase()
            ->groupBy('booked_at')
            ->orderBy('booked_at')
            ->get(['booked_at', DB::raw('sum(amount_minor) as total')]);

        $running = 0;
        $lowest = null;

        foreach ($days as $row) {
            $date = substr((string) $row->booked_at, 0, 10);

            // The first day after `$day`, with nothing on `$day` itself: what the account held at the end of
            // that day is what it held before this one.
            if ($lowest === null && $date > $day) {
                $lowest = $running;
            }

            $running += (int) $row->total;

            if ($date >= $day) {
                $lowest = min($lowest ?? $running, $running);
            }
        }

        // Nothing on or after `$day`: what it holds now is what it held then.
        return $lowest ?? $running;
    }
}
