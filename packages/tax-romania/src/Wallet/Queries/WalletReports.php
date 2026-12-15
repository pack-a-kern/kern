<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Wallet\Queries;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Kern\Platform\Money\Shares;
use Kern\Platform\Tenancy\TenantContext;
use Kern\TaxRomania\Wallet\Enums\AccountKind;
use Kern\TaxRomania\Wallet\Enums\TransactionClassificationStatus;
use Kern\TaxRomania\Wallet\Models\FinancialAccount;
use Kern\TaxRomania\Wallet\Models\FinancialTransaction;
use Kern\TaxRomania\Wallet\Services\DepositMovements;
use Kern\TaxRomania\Wallet\Services\TagDirectory;

/**
 * What a year of transactions adds up to: by tag, by bank, by category.
 *
 * ## Why the totals are per currency
 *
 * Because 100 EUR and 100 RON are not 200 of anything. Every figure here is grouped by its own
 * currency and reported that way — the dashboard converts for display with a rate and a date beside
 * it, and a report that quietly added them would be inventing a number nobody can check.
 *
 * ## Why these three questions
 *
 * They are the ones tags and banks were added for: "what did I spend on food", "how much came
 * through each bank", "what did each category come to". None of them is a tax figure — a return is
 * computed by the tax engine from versioned rules, and these are a person reading their own year.
 *
 * ## What is left out
 *
 * A deposit's own funding transfer and a cash holding's declared value: neither is a payment anybody
 * made, and both would appear as enormous outliers in a report about spending.
 */
final readonly class WalletReports
{
    /**
     * Per direction, so the panel shows ten rows: the five biggest payments and the five biggest
     * receipts. Few enough that decrypting each one's counterparty is not a cost worth naming, and
     * enough that a year's totals have something behind them.
     */
    private const int LARGEST = 5;

    /** How many lines a ranked breakdown shows before the tail stops being worth a row. */
    private const int BREAKDOWN = 10;

    public function __construct(
        private TenantContext $tenant,
        private TagDirectory $tags,
        private DuplicateTransactionGroups $duplicates,
    ) {
    }

    /**
     * @return array{
     *     by_tag: list<array{tag_id: string, name: string, currency_code: string, total_minor: int, months: list<array{month: string, amount_minor: int}>}>,
     *     by_bank: list<array{bank_id: ?string, name: ?string, currency_code: string, in_minor: int, out_minor: int}>,
     *     by_category: list<array{category_code: string, currency_code: string, total_minor: int}>,
     *     by_counterparty: list<array{name: ?string, currency_code: string, total_minor: int, count: int}>,
     *     counterparty_totals: list<array{currency_code: string, total_minor: int}>,
     *     by_account: list<array{account_id: string, name: ?string, kind: string, currency_code: string, in_minor: int, out_minor: int}>,
     *     years: list<int>,
     *     totals: list<array{currency_code: string, in_minor: int, out_minor: int, count: int, net_minor: int, in_change: ?string, out_change: ?string, kept_share: ?string, activity_share: ?string}>,
     *     cash_flow: list<array{month: string, currency_code: string, in_minor: int, out_minor: int, count: int, top_category: ?string, net_minor: int, out_bar: string}>,
     *     largest: list<array{id: string, booked_at: string, counterparty: ?string, description: ?string, currency_code: string, amount_minor: int}>,
     *     attention: array{unclassified_count: int, unclassified_minor: list<array{currency_code: string, total_minor: int}>, duplicate_groups: int, total_count: int, classified_count: int, classified_share: string},
     *     breakdowns: list<array{currency_code: string, category: array{total_minor: int, rows: list<array<string, mixed>>}, tag: array{total_minor: int, rows: list<array<string, mixed>>}, merchant: array{total_minor: int, rows: list<array<string, mixed>>}}>
     * }
     */
    public function between(string $from, string $to): array
    {
        $totals = $this->totals($from, $to);
        $previous = $this->totals(...$this->precedingPeriod($from, $to));
        $byTag = $this->byTag($from, $to);
        $byCategory = $this->byCategory($from, $to);
        $byCounterparty = $this->byCounterparty($from, $to);
        $counterpartyTotals = $this->counterpartyTotals($from, $to);
        $attention = $this->attention($from, $to);
        $largest = $this->largest($from, $to);

        return [
            'years' => $this->years(),
            'totals' => $this->measured($totals, $previous, $attention['total_count']),
            'by_tag' => $byTag,
            'by_bank' => $this->byBank($from, $to),
            'by_category' => $byCategory,
            'by_counterparty' => $byCounterparty,
            'counterparty_totals' => $counterpartyTotals,
            'by_account' => $this->byAccount($from, $to),
            'cash_flow' => $this->barred($this->cashFlow($from, $to)),
            'largest' => $largest,
            'attention' => [
                ...$attention,
                // Rows somebody has said what they are, and their share of the period's — all of them, in a
                // period with none: nothing in it is left to sort out.
                'classified_count' => $attention['total_count'] - $attention['unclassified_count'],
                'classified_share' => Shares::part($attention['total_count'] - $attention['unclassified_count'], $attention['total_count']) ?? '1.0000',
            ],
            'breakdowns' => $this->breakdowns($byCategory, $byTag, $byCounterparty, $counterpartyTotals),
        ];
    }

    /**
     * One month, read the way a person reads it: what came in and what went out, who it was with, and
     * what it was spent on — every party and every category, not a top ten, because a month is small
     * enough to show whole. Each figure is per currency, for the reason this class opens with.
     *
     * Every number is worked out here and the screen adds up nothing of its own, so a figure the
     * report shows is a figure the report stands behind. The comparison is against the month before
     * of the same length, so "versus last month" is a like-for-like even in February.
     *
     * @return array{
     *     month: string, in_progress: bool, days_in_month: int, days_elapsed: int,
     *     summary: list<array{currency_code: string, in_minor: int, out_minor: int, count: int, net_minor: int, in_change: ?string, out_change: ?string, kept_share: ?string, activity_share: ?string}>,
     *     breakdowns: list<array{currency_code: string, category: array{total_minor: int, rows: list<array<string, mixed>>}, tag: array{total_minor: int, rows: list<array<string, mixed>>}, merchant: array{total_minor: int, rows: list<array<string, mixed>>}}>,
     *     income: list<array{currency_code: string, total_minor: int, rows: list<array<string, mixed>>}>,
     *     pace: list<array{currency_code: string, out_minor: int, avg_out_minor: int, projected_out_minor: int, biggest_day: ?string, biggest_out_minor: int}>,
     *     daily: list<array{currency_code: string, days: list<array{day: string, in_minor: int, out_minor: int}>}>
     * }
     */
    public function month(string $month): array
    {
        [$from, $to] = $this->monthRange($month);
        [$inProgress, $daysInMonth, $daysElapsed] = $this->monthProgress($month);

        // The previous calendar month, not the preceding N days: a month view says "versus February",
        // so February is Feb 1–28, not the 31 days before March 1 that would reach back into January.
        $previousMonth = CarbonImmutable::parse($month . '-01', 'UTC')->subMonth()->format('Y-m');
        [$prevFrom, $prevTo] = $this->monthRange($previousMonth);

        $totals = $this->totals($from, $to);
        // The denominator for each currency's share of the month's movements — the same count the year
        // report takes from `attention`, summed here from the totals so the month needs no second scan.
        $movements = (int) array_sum(array_column($totals, 'count'));
        $daily = $this->daily($from, $to);

        return [
            'month' => $month,
            'in_progress' => $inProgress,
            'days_in_month' => $daysInMonth,
            'days_elapsed' => $daysElapsed,
            'summary' => $this->measured($totals, $this->totals($prevFrom, $prevTo), $movements),
            // "Where it went", exactly as the year report breaks spending down — by category, tag and
            // party — so the month reuses that panel rather than a second way of saying the same thing.
            'breakdowns' => $this->breakdowns(
                $this->byCategory($from, $to),
                $this->byTag($from, $to),
                $this->byCounterparty($from, $to),
                $this->counterpartyTotals($from, $to),
            ),
            // "Where it came from": every payer ranked. Income is a handful of sources a month, so this
            // stays uncapped and the screen shows the largest few with the rest a click away.
            'income' => self::rankedByCurrency($this->parties($from, $to, 'in', null)),
            'pace' => $this->pace($daily, $daysInMonth, $daysElapsed, $inProgress),
            'daily' => $daily,
        ];
    }

    /**
     * The same rows split by currency and ranked within each — the shape the month panels read: one
     * entry per currency, a whole and its rows largest first with share and bar. The whole is the sum
     * of every row, because the month lists them all; there is no capped tail to measure against.
     *
     * @param  list<array<string, mixed>&array{currency_code: string, total_minor: int}>  $rows
     * @return list<array{currency_code: string, total_minor: int, rows: list<array<string, mixed>>}>
     */
    private static function rankedByCurrency(array $rows): array
    {
        $result = [];

        foreach (array_values(array_unique(array_column($rows, 'currency_code'))) as $currency) {
            $sub = array_map(
                static function (array $row): array {
                    unset($row['currency_code']);

                    return $row;
                },
                array_values(array_filter($rows, static fn (array $row): bool => $row['currency_code'] === $currency)),
            );

            $result[] = ['currency_code' => $currency, ...self::ranked($sub, null)];
        }

        return $result;
    }

    /**
     * One page of the month's parties — the full table under the "where it went / came from" summary.
     *
     * The table enumerates every counterparty, which a month can have thousands of, so it pages in the
     * database: one currency and one direction, ordered by size, `offset`/`limit` applied before a
     * single name is read. Only the page's rows come back, and only the page's names are decrypted —
     * one decrypt per party on the page — so the cost is the page size, not the month's breadth. No
     * free-text search and no name ordering are offered, because the name is a blind index (exact match
     * only) and either would mean decrypting every party to answer, which is the cost this paging
     * exists to avoid.
     *
     * `share` is the party's slice of the whole direction; `bar` its length against the largest party,
     * measured once for the currency so bars stay on one scale across pages. The party's main category
     * and its tags are gathered for the page's parties in two further queries.
     *
     * @return array{total: int, grand_minor: int, per_page: int, page: int, rows: list<array{key: string, name: ?string, count: int, total_minor: int, share: string, bar: string, last_at: string, category: ?string, tags: list<string>}>}
     */
    public function monthPayees(string $month, string $currency, string $direction, int $page, int $perPage): array
    {
        [$from, $to] = $this->monthRange($month);
        $comparator = $direction === 'in' ? '>' : '<';
        $per = max(1, min($perPage, 50));
        $offset = max(0, $page) * $per;

        $scope = fn (): \Illuminate\Database\Query\Builder => $this->base($from, $to)
            ->where('financial_transactions.currency_code', $currency)
            ->where('amount_minor', $comparator, 0)
            ->whereNotNull('counterparty_blind_index');

        // Party count and the direction's whole, in one pass — the pager's total and each share's base.
        $summary = $scope()->first([
            DB::raw('count(distinct counterparty_blind_index) as parties'),
            DB::raw('sum(abs(amount_minor)) as grand'),
        ]);
        $total = (int) ($summary->parties ?? 0);
        $grand = (int) ($summary->grand ?? 0);

        // The largest party's total, for a bar scale that does not shift from one page to the next.
        $largestRow = $scope()
            ->groupBy('counterparty_blind_index')
            ->orderByRaw('sum(abs(amount_minor)) desc')
            ->limit(1)
            ->first([DB::raw('sum(abs(amount_minor)) as total')]);
        $largest = (int) ($largestRow->total ?? 0);

        $rows = $scope()
            ->groupBy('counterparty_blind_index')
            ->orderByRaw('sum(abs(amount_minor)) desc')
            ->offset($offset)
            ->limit($per)
            ->get([
                'counterparty_blind_index',
                DB::raw('sum(abs(amount_minor)) as total'),
                DB::raw('count(*) as rows_count'),
                DB::raw('max(booked_at) as last_at'),
                DB::raw('min(financial_transactions.id::text) as sample_id'),
            ]);

        $sampleIds = array_map(static fn (object $row): string => (string) $row->sample_id, $rows->all());
        $names = [];

        foreach (array_chunk($sampleIds, 500) as $chunk) {
            foreach (
                FinancialTransaction::query()
                    ->whereIn('id', $chunk)
                    ->get(['id', 'tax_subject_id', 'counterparty_ciphertext']) as $transaction
            ) {
                $names[$transaction->id] = $transaction->counterparty_ciphertext;
            }
        }

        $indexes = array_values(array_map(static fn (object $row): string => (string) $row->counterparty_blind_index, $rows->all()));
        $categories = $this->categoriesForParties($from, $to, $currency, $comparator, $indexes);
        $tags = $this->tagsForParties($from, $to, $currency, $comparator, $indexes);

        $result = [];

        foreach ($rows as $row) {
            $amount = (int) $row->total;
            $index = (string) $row->counterparty_blind_index;

            $result[] = [
                'key' => (string) $row->sample_id,
                'name' => $names[(string) $row->sample_id] ?? null,
                'count' => (int) $row->rows_count,
                'total_minor' => $amount,
                'share' => Shares::part($amount, $grand) ?? '0',
                'bar' => Shares::part($amount, $largest) ?? '0',
                'last_at' => substr((string) $row->last_at, 0, 10),
                'category' => $categories[$index] ?? null,
                'tags' => $tags[$index] ?? [],
            ];
        }

        return ['total' => $total, 'grand_minor' => $grand, 'per_page' => $per, 'page' => max(0, $page), 'rows' => $result];
    }

    /**
     * The category each of the given parties' money mostly falls under, for the page's rows only.
     *
     * One code per party — the largest category by amount — so the table can say what kind of spend a
     * payee is without a second breakdown beside it. The top is picked in PHP from the grouped sums
     * rather than with a per-group top-N in SQL, so the result is identical on both database engines
     * the suite runs. Category codes are not encrypted, so no name is decrypted here.
     *
     * @param  list<string>  $indexes
     * @return array<string, string>
     */
    private function categoriesForParties(string $from, string $to, string $currency, string $comparator, array $indexes): array
    {
        if ($indexes === []) {
            return [];
        }

        $rows = $this->base($from, $to)
            ->join('transaction_splits', 'transaction_splits.transaction_id', '=', 'financial_transactions.id')
            ->where('financial_transactions.currency_code', $currency)
            ->where('financial_transactions.amount_minor', $comparator, 0)
            ->whereIn('counterparty_blind_index', $indexes)
            ->groupBy('counterparty_blind_index', 'transaction_splits.category_code')
            ->get([
                'counterparty_blind_index',
                'transaction_splits.category_code',
                DB::raw('sum(abs(transaction_splits.amount_minor)) as total'),
            ]);

        $best = [];
        $top = [];

        foreach ($rows as $row) {
            $index = (string) $row->counterparty_blind_index;
            $amount = (int) $row->total;

            if ($amount > ($best[$index] ?? -1)) {
                $best[$index] = $amount;
                $top[$index] = (string) $row->category_code;
            }
        }

        return $top;
    }

    /**
     * The distinct tag names on each of the given parties' transactions, for the page's rows only.
     *
     * Keyed by blind index because that is what the page's rows carry; the names are the taxpayer's
     * own tags, decrypted once for the whole set as the tag breakdown does it.
     *
     * @param  list<string>  $indexes
     * @return array<string, list<string>>
     */
    private function tagsForParties(string $from, string $to, string $currency, string $comparator, array $indexes): array
    {
        if ($indexes === []) {
            return [];
        }

        $names = $this->tags->all();
        $rows = $this->base($from, $to)
            ->join('transaction_tags', 'transaction_tags.transaction_id', '=', 'financial_transactions.id')
            ->where('financial_transactions.currency_code', $currency)
            ->where('amount_minor', $comparator, 0)
            ->whereIn('counterparty_blind_index', $indexes)
            ->groupBy('counterparty_blind_index', 'transaction_tags.tag_id')
            ->get(['counterparty_blind_index', 'transaction_tags.tag_id']);

        $map = [];

        foreach ($rows as $row) {
            $name = $names[(string) $row->tag_id] ?? '';

            if ($name !== '') {
                $map[(string) $row->counterparty_blind_index][] = $name;
            }
        }

        return $map;
    }

    /**
     * Money in and out for each day of the month, per currency — what the pace is worked out from and
     * what a daily strip draws, in one grouped query rather than a scan per day.
     *
     * @return list<array{currency_code: string, days: list<array{day: string, in_minor: int, out_minor: int}>}>
     */
    private function daily(string $from, string $to): array
    {
        $rows = $this->base($from, $to)
            ->groupBy(DB::raw("to_char(booked_at, 'YYYY-MM-DD')"), 'financial_transactions.currency_code')
            ->orderBy(DB::raw("to_char(booked_at, 'YYYY-MM-DD')"))
            ->get([
                DB::raw("to_char(booked_at, 'YYYY-MM-DD') as day"),
                'financial_transactions.currency_code',
                DB::raw('sum(case when amount_minor > 0 then amount_minor else 0 end) as money_in'),
                DB::raw('sum(case when amount_minor < 0 then -amount_minor else 0 end) as money_out'),
            ]);

        $byCurrency = [];

        foreach ($rows as $row) {
            $byCurrency[(string) $row->currency_code][] = [
                'day' => (string) $row->day,
                'in_minor' => (int) $row->money_in,
                'out_minor' => (int) $row->money_out,
            ];
        }

        $result = [];

        foreach ($byCurrency as $currency => $days) {
            $result[] = ['currency_code' => $currency, 'days' => $days];
        }

        return $result;
    }

    /**
     * The month's spending pace, per currency, from the daily figures already in hand: what has gone
     * out, the average a day over the days elapsed, what that projects to by month-end while the month
     * is still running (the month's own total once it is over), and the single heaviest day.
     *
     * @param  list<array{currency_code: string, days: list<array{day: string, in_minor: int, out_minor: int}>}>  $daily
     * @return list<array{currency_code: string, out_minor: int, avg_out_minor: int, projected_out_minor: int, biggest_day: ?string, biggest_out_minor: int}>
     */
    private function pace(array $daily, int $daysInMonth, int $daysElapsed, bool $inProgress): array
    {
        $result = [];

        foreach ($daily as $entry) {
            $out = array_sum(array_column($entry['days'], 'out_minor'));
            $biggestDay = null;
            $biggestOut = 0;

            foreach ($entry['days'] as $day) {
                if ($day['out_minor'] > $biggestOut) {
                    $biggestOut = $day['out_minor'];
                    $biggestDay = $day['day'];
                }
            }

            $average = $daysElapsed > 0 ? intdiv($out, $daysElapsed) : 0;

            $result[] = [
                'currency_code' => $entry['currency_code'],
                'out_minor' => $out,
                'avg_out_minor' => $average,
                'projected_out_minor' => $inProgress ? $average * $daysInMonth : $out,
                'biggest_day' => $biggestDay,
                'biggest_out_minor' => $biggestOut,
            ];
        }

        return $result;
    }

    /**
     * The first and last day of a `YYYY-MM` month.
     *
     * @return array{0: string, 1: string}
     */
    private function monthRange(string $month): array
    {
        $start = CarbonImmutable::parse($month . '-01', 'UTC')->startOfMonth();

        return [$start->toDateString(), $start->endOfMonth()->toDateString()];
    }

    /**
     * Whether the month is the one running now, how many days it holds, and how many have passed —
     * the whole month for one that is over, the day-of-month today for the current one. The pace
     * projects from the days elapsed, so a month just begun is not read as a year of near-zero spend.
     *
     * @return array{0: bool, 1: int, 2: int}
     */
    private function monthProgress(string $month): array
    {
        $start = CarbonImmutable::parse($month . '-01', 'UTC')->startOfMonth();
        $now = CarbonImmutable::now('UTC');
        $inProgress = $start->isSameMonth($now, true);

        return [$inProgress, $start->daysInMonth, $inProgress ? $now->day : $start->daysInMonth];
    }

    /**
     * Each currency's totals with what the screen says of them, worked out here: the net, how far each
     * direction moved from the same length of time before (null when there was nothing then), what share of
     * the money in was kept, and what share of the period's movements were in this currency.
     *
     * @param  list<array{currency_code: string, in_minor: int, out_minor: int, count: int}>  $totals
     * @param  list<array{currency_code: string, in_minor: int, out_minor: int, count: int}>  $previous
     * @return list<array{currency_code: string, in_minor: int, out_minor: int, count: int, net_minor: int, in_change: ?string, out_change: ?string, kept_share: ?string, activity_share: ?string}>
     */
    private function measured(array $totals, array $previous, int $totalCount): array
    {
        $before = array_column($previous, null, 'currency_code');

        return array_map(static function (array $row) use ($before, $totalCount): array {
            $then = $before[$row['currency_code']] ?? ['in_minor' => 0, 'out_minor' => 0];
            $net = $row['in_minor'] - $row['out_minor'];

            return [
                ...$row,
                'net_minor' => $net,
                'in_change' => Shares::change($row['in_minor'], $then['in_minor']),
                'out_change' => Shares::change($row['out_minor'], $then['out_minor']),
                'kept_share' => Shares::part($net, $row['in_minor']),
                'activity_share' => Shares::part($row['count'], $totalCount),
            ];
        }, $totals);
    }

    /**
     * Each month with its net, and its spending against the period's largest month in its currency — the
     * length of its bar, all of a currency's bars on one scale.
     *
     * @param  list<array{month: string, currency_code: string, in_minor: int, out_minor: int, count: int, top_category: ?string}>  $months
     * @return list<array{month: string, currency_code: string, in_minor: int, out_minor: int, count: int, top_category: ?string, net_minor: int, out_bar: string}>
     */
    private function barred(array $months): array
    {
        $bars = [];

        foreach (array_unique(array_column($months, 'currency_code')) as $currency) {
            $rows = array_filter($months, static fn (array $month): bool => $month['currency_code'] === $currency);
            $bars += Shares::ofLargest(array_map(static fn (array $month): int => $month['out_minor'], $rows));
        }

        return array_map(
            static fn (array $month, int $index): array => [...$month, 'net_minor' => $month['in_minor'] - $month['out_minor'], 'out_bar' => $bars[$index]],
            $months,
            array_keys($months),
        );
    }

    /**
     * What the spending was, three ways, per currency — by category, by tag and by party — each ranked
     * largest first with its share of the whole and its bar against the largest. Categories and tags count
     * money out only, by its size; parties are the ten largest, so their whole is every named party's.
     *
     * @param  list<array{category_code: string, currency_code: string, total_minor: int}>  $byCategory
     * @param  list<array{tag_id: string, name: string, currency_code: string, total_minor: int, months: list<array{month: string, amount_minor: int}>}>  $byTag
     * @param  list<array{key: string, name: ?string, currency_code: string, total_minor: int, count: int}>  $byCounterparty
     * @param  list<array{currency_code: string, total_minor: int}>  $counterpartyTotals
     * @return list<array{currency_code: string, category: array{total_minor: int, rows: list<array<string, mixed>>}, tag: array{total_minor: int, rows: list<array<string, mixed>>}, merchant: array{total_minor: int, rows: list<array<string, mixed>>}}>
     */
    private function breakdowns(array $byCategory, array $byTag, array $byCounterparty, array $counterpartyTotals): array
    {
        $currencies = array_values(array_unique([
            ...array_column($byCategory, 'currency_code'),
            ...array_column($byTag, 'currency_code'),
            ...array_column($byCounterparty, 'currency_code'),
        ]));
        $partyWholes = array_column($counterpartyTotals, 'total_minor', 'currency_code');
        $result = [];

        foreach ($currencies as $currency) {
            $spent = array_filter($byCategory, static fn (array $row): bool => $row['currency_code'] === $currency && $row['total_minor'] < 0);
            $tagged = array_filter($byTag, static fn (array $row): bool => $row['currency_code'] === $currency);
            $parties = array_values(array_filter($byCounterparty, static fn (array $row): bool => $row['currency_code'] === $currency));

            $result[] = [
                'currency_code' => $currency,
                'category' => self::ranked(array_map(static fn (array $row): array => ['key' => $row['category_code'], 'total_minor' => abs($row['total_minor'])], $spent), null),
                'tag' => self::ranked(array_map(static fn (array $row): array => ['key' => $row['tag_id'], 'name' => $row['name'], 'total_minor' => abs($row['total_minor'])], $tagged), null),
                'merchant' => self::ranked(
                    array_map(static fn (array $row, int $index): array => ['key' => $index . '-' . ($row['name'] ?? ''), 'name' => $row['name'], 'count' => $row['count'], 'total_minor' => $row['total_minor']], $parties, array_keys($parties)),
                    $partyWholes[$currency] ?? 0,
                ),
            ];
        }

        return $result;
    }

    /**
     * Rows largest first, each with its share of the whole — theirs, or `$whole` where they are only the
     * largest of more — and its bar against the largest.
     *
     * @param  array<array-key, array<string, mixed>&array{total_minor: int}>  $rows
     * @return array{total_minor: int, rows: list<array<string, mixed>>}
     */
    private static function ranked(array $rows, ?int $whole): array
    {
        usort($rows, static fn (array $a, array $b): int => $b['total_minor'] <=> $a['total_minor']);
        $totals = array_column($rows, 'total_minor');
        $whole ??= array_sum($totals);
        $bars = Shares::ofLargest($totals);

        return [
            'total_minor' => $whole,
            'rows' => array_map(
                static fn (array $row, int $index): array => [...$row, 'share' => Shares::part($row['total_minor'], $whole) ?? '0', 'bar' => $bars[$index]],
                $rows,
                array_keys($rows),
            ),
        ];
    }

    /**
     * The years this taxpayer actually has transactions in, newest first.
     *
     * Offered instead of the last four calendar years, which is a menu of mostly empty reports for
     * somebody who started in March and a menu missing their history for somebody who imported ten
     * years of statements. Deliberately not bounded by the period being viewed — it is the list of
     * periods available, so bounding it by one of them would leave a menu that cannot be left.
     *
     * @return list<int>
     */
    private function years(): array
    {
        $rows = DB::table('financial_transactions')
            ->where('tax_subject_id', $this->tenant->currentTenantId())
            ->groupBy(DB::raw('extract(year from booked_at)'))
            ->orderBy(DB::raw('extract(year from booked_at)'), 'desc')
            ->get([DB::raw('extract(year from booked_at) as year')]);

        return array_values(array_map(static fn (object $row): int => (int) $row->year, $rows->all()));
    }

    /**
     * The same length of time, immediately before — what "versus last year" compares against.
     *
     * Measured rather than assumed to be a calendar year: the period may be a rolling twelve months
     * or any range the caller passed, and comparing a half-year against a full one would report a
     * halving that never happened.
     *
     * @return array{0: string, 1: string}
     */
    private function precedingPeriod(string $from, string $to): array
    {
        $start = CarbonImmutable::parse($from);
        $end = CarbonImmutable::parse($to);
        $days = $start->diffInDays($end) + 1;

        return [$start->subDays($days)->toDateString(), $start->subDay()->toDateString()];
    }

    /**
     * What the period came to, per currency: in, out, and how many movements made it.
     *
     * The figures the screen leads with, and the ones every panel below is a breakdown of. Counted
     * here rather than summed from `cash_flow` on the client, so a month with no rows cannot quietly
     * drop out of a total.
     *
     * @return list<array{currency_code: string, in_minor: int, out_minor: int, count: int}>
     */
    private function totals(string $from, string $to): array
    {
        $rows = $this->base($from, $to)
            ->groupBy('financial_transactions.currency_code')
            ->get([
                'financial_transactions.currency_code',
                DB::raw('sum(case when amount_minor > 0 then amount_minor else 0 end) as money_in'),
                DB::raw('sum(case when amount_minor < 0 then -amount_minor else 0 end) as money_out'),
                DB::raw('count(*) as rows_count'),
            ]);

        $result = [];

        foreach ($rows as $row) {
            $result[] = [
                'currency_code' => (string) $row->currency_code,
                'in_minor' => (int) $row->money_in,
                'out_minor' => (int) $row->money_out,
                'count' => (int) $row->rows_count,
            ];
        }

        return $result;
    }

    /**
     * Money in and money out, month by month.
     *
     * The same shape `byTag` already produces per tag, but for everything at once — which is the
     * question a person actually opens a report with, and the one the three breakdowns could only
     * answer by being added up by eye.
     *
     * Per currency, like every other figure here: a month holding 100 EUR in and 100 RON out has no
     * single net number, and inventing one is the thing this class refuses to do.
     *
     * @return list<array{month: string, currency_code: string, in_minor: int, out_minor: int, count: int, top_category: ?string}>
     */
    private function cashFlow(string $from, string $to): array
    {
        $rows = $this->base($from, $to)
            ->groupBy(DB::raw("to_char(booked_at, 'YYYY-MM')"), 'financial_transactions.currency_code')
            ->orderBy(DB::raw("to_char(booked_at, 'YYYY-MM')"))
            ->get([
                DB::raw("to_char(booked_at, 'YYYY-MM') as month"),
                'financial_transactions.currency_code',
                DB::raw('sum(case when amount_minor > 0 then amount_minor else 0 end) as money_in'),
                DB::raw('sum(case when amount_minor < 0 then -amount_minor else 0 end) as money_out'),
                DB::raw('count(*) as rows_count'),
            ]);

        $top = $this->topCategoryByMonth($from, $to);
        $result = [];

        foreach ($rows as $row) {
            $month = (string) $row->month;

            $result[] = [
                'month' => $month,
                'currency_code' => (string) $row->currency_code,
                'in_minor' => (int) $row->money_in,
                'out_minor' => (int) $row->money_out,
                'count' => (int) $row->rows_count,
                'top_category' => $top[$month] ?? null,
            ];
        }

        return $result;
    }

    /**
     * The category each month spent most on.
     *
     * One query for the whole year rather than one per month: twelve round trips to label twelve
     * rows is the shape that makes a table feel slow for no reason a reader could name.
     *
     * @return array<string, string>
     */
    private function topCategoryByMonth(string $from, string $to): array
    {
        $rows = $this->base($from, $to)
            ->join('transaction_splits', 'transaction_splits.transaction_id', '=', 'financial_transactions.id')
            ->where('transaction_splits.amount_minor', '<', 0)
            ->groupBy(DB::raw("to_char(booked_at, 'YYYY-MM')"), 'transaction_splits.category_code')
            ->orderByRaw("to_char(booked_at, 'YYYY-MM'), sum(-transaction_splits.amount_minor) desc")
            ->get([
                DB::raw("to_char(booked_at, 'YYYY-MM') as month"),
                'transaction_splits.category_code',
            ]);

        $top = [];

        foreach ($rows as $row) {
            // Ordered biggest-first within each month, so the first one seen is the answer.
            $top[(string) $row->month] ??= (string) $row->category_code;
        }

        return $top;
    }

    /**
     * What went out to each counterparty, biggest first — the ten the year report ranks.
     *
     * @return list<array{key: string, name: ?string, currency_code: string, total_minor: int, count: int}>
     */
    private function byCounterparty(string $from, string $to): array
    {
        return $this->parties($from, $to, 'out', self::BREAKDOWN);
    }

    /**
     * What moved to or from each named party, biggest first.
     *
     * The one breakdown that has to decrypt, so it is built to decrypt as little as possible: group
     * by the blind index, which needs no key, order by size, and open one name per group — a decrypt
     * per party, never per transaction, where the ledger would be thousands.
     *
     * `$direction` is `'out'` (money the taxpayer paid) or `'in'` (money received); either way the
     * total is reported positive, because a list of outgoings or of incomings does not need a sign to
     * say which it is. `$limit` caps the list for the year report, whose party tail would be thousands
     * of names; the month report passes `null` and takes them all, because one month holds few enough
     * distinct parties to open every name.
     *
     * @return list<array{key: string, name: ?string, currency_code: string, total_minor: int, count: int}>
     */
    private function parties(string $from, string $to, string $direction, ?int $limit): array
    {
        $builder = $this->base($from, $to)
            ->where('amount_minor', $direction === 'in' ? '>' : '<', 0)
            ->whereNotNull('counterparty_blind_index')
            ->groupBy('counterparty_blind_index', 'financial_transactions.currency_code')
            ->orderByRaw('sum(abs(amount_minor)) desc');

        if ($limit !== null) {
            $builder->limit($limit);
        }

        $rows = $builder->get([
            'counterparty_blind_index',
            'financial_transactions.currency_code',
            DB::raw('sum(abs(amount_minor)) as total'),
            DB::raw('count(*) as rows_count'),
            DB::raw('min(financial_transactions.id::text) as sample_id'),
        ]);

        $sampleIds = array_map(static fn (object $row): string => (string) $row->sample_id, $rows->all());
        $names = [];

        // Open one sample row per party to read its name — never per transaction. Only the three columns
        // the name needs are loaded: the id and tax_subject_id the `Encrypted` cast builds its AAD and DEK
        // from, and the ciphertext itself; and the ids are read in chunks, so a month with thousands of
        // distinct parties stays a few light queries, not one vast `IN (…)` hydrating every column.
        foreach (array_chunk($sampleIds, 500) as $chunk) {
            foreach (
                FinancialTransaction::query()
                    ->whereIn('id', $chunk)
                    ->get(['id', 'tax_subject_id', 'counterparty_ciphertext']) as $transaction
            ) {
                $names[$transaction->id] = $transaction->counterparty_ciphertext;
            }
        }

        $result = [];

        foreach ($rows as $row) {
            $result[] = [
                // The group's sample transaction id is unique per party and already in hand — a stable key
                // for the client's list, where names repeat or are null, at no extra query.
                'key' => (string) $row->sample_id,
                'name' => $names[(string) $row->sample_id] ?? null,
                'currency_code' => (string) $row->currency_code,
                'total_minor' => (int) $row->total,
                'count' => (int) $row->rows_count,
            ];
        }

        return $result;
    }

    /**
     * What was paid to a named party, per currency — every one of them, not only the ten `byCounterparty`
     * names: the whole the screen measures each of those ten against.
     *
     * @return list<array{currency_code: string, total_minor: int}>
     */
    private function counterpartyTotals(string $from, string $to): array
    {
        return array_values(array_map(static fn (object $row): array => [
            'currency_code' => (string) $row->currency_code,
            'total_minor' => (int) $row->total,
        ], $this->base($from, $to)
            ->where('amount_minor', '<', 0)
            ->whereNotNull('counterparty_blind_index')
            ->groupBy('financial_transactions.currency_code')
            ->get(['financial_transactions.currency_code', DB::raw('sum(-amount_minor) as total')])
            ->all()));
    }

    /**
     * What moved through each source — the same question as `byBank`, asked of accounts.
     *
     * A person with two cards at one bank sees one line there and two here, which is the difference
     * the tab exists for. Named from the account's own display name, which is encrypted, so the
     * names are opened a handful at a time like the counterparties above.
     *
     * @return list<array{account_id: string, name: ?string, kind: string, currency_code: string, in_minor: int, out_minor: int}>
     */
    private function byAccount(string $from, string $to): array
    {
        $rows = $this->base($from, $to)
            ->groupBy('financial_transactions.account_id', 'financial_transactions.currency_code')
            ->get([
                'financial_transactions.account_id',
                'financial_transactions.currency_code',
                DB::raw('sum(case when amount_minor > 0 then amount_minor else 0 end) as money_in'),
                DB::raw('sum(case when amount_minor < 0 then -amount_minor else 0 end) as money_out'),
            ]);

        $accountIds = array_map(static fn (object $row): string => (string) $row->account_id, $rows->all());
        $accounts = [];

        if ($accountIds !== []) {
            foreach (FinancialAccount::query()->whereIn('id', $accountIds)->get() as $account) {
                $accounts[$account->id] = $account;
            }
        }

        $result = [];

        foreach ($rows as $row) {
            $account = $accounts[(string) $row->account_id] ?? null;

            $result[] = [
                'account_id' => (string) $row->account_id,
                'name' => $account?->display_name_ciphertext,
                'kind' => $account === null ? '' : $account->kind->value,
                'held_at' => $account?->held_at?->value,
                'currency_code' => (string) $row->currency_code,
                'in_minor' => (int) $row->money_in,
                'out_minor' => (int) $row->money_out,
            ];
        }

        usort($result, static fn (array $a, array $b): int => ($b['in_minor'] + $b['out_minor']) <=> ($a['in_minor'] + $a['out_minor']));

        return $result;
    }

    /**
     * The handful of movements big enough to explain a total — in each currency the period holds.
     *
     * Per currency, because sizes in two currencies are not comparable: ranked together, 400 lei came
     * above 100 euro, and the screen — which shows one currency at a time — filtered nothing out, so the
     * panel listed rows of a currency the page was not speaking in. Each currency gets its own few in
     * each direction, and the screen shows the ones in the currency chosen.
     *
     * Hydrated as models rather than read as rows, because the counterparty and the description are
     * encrypted and the cast is what knows how to open them. That costs a model per row, which is
     * why this is capped — the cap is the point of the panel, not a limitation of it.
     *
     * @return list<array{id: string, booked_at: string, counterparty: ?string, description: ?string, currency_code: string, amount_minor: int}>
     */
    private function largest(string $from, string $to): array
    {
        $ids = [];

        foreach ($this->base($from, $to)->distinct()->pluck('financial_transactions.currency_code') as $currency) {
            foreach (['<' => 'asc', '>' => 'desc'] as $sign => $order) {
                $rows = $this->base($from, $to)
                    ->where('financial_transactions.currency_code', $currency)
                    ->where('amount_minor', $sign, 0)
                    ->orderBy('amount_minor', $order)
                    // Equal amounts in a fixed order, so the same ledger always gives the same list.
                    ->orderBy('financial_transactions.id')
                    ->limit(self::LARGEST)
                    ->pluck('financial_transactions.id');

                foreach ($rows as $id) {
                    if (is_string($id)) {
                        $ids[] = $id;
                    }
                }
            }
        }

        if ($ids === []) {
            return [];
        }

        $result = [];

        foreach (FinancialTransaction::query()->whereIn('id', $ids)->get() as $transaction) {
            $result[] = [
                'id' => $transaction->id,
                'booked_at' => $transaction->booked_at->toDateString(),
                'counterparty' => $transaction->counterparty_ciphertext,
                'description' => $transaction->description_ciphertext,
                'currency_code' => $transaction->currency_code,
                'amount_minor' => $transaction->amount_minor,
            ];
        }

        // By size whichever way the money went: what was large enough to move the totals does not care
        // which. Within a currency, which is the only place the screen compares them.
        usort($result, static fn (array $a, array $b): int => abs($b['amount_minor']) <=> abs($a['amount_minor']));

        return $result;
    }

    /**
     * What would make this report wrong if left alone.
     *
     * Two things, both already defined elsewhere and deliberately not redefined here: money in that
     * nobody has said what it is — the worklist `WalletQuery` offers, which is income-only because
     * what goes out is spending unless someone says otherwise — and the lookalike groups the
     * duplicates view suggests, on the same day/amount/currency rule, so the two screens cannot
     * disagree about how many there are.
     *
     * @return array{unclassified_count: int, unclassified_minor: list<array{currency_code: string, total_minor: int}>, duplicate_groups: int, total_count: int}
     */
    private function attention(string $from, string $to): array
    {
        $unclassified = $this->base($from, $to)
            ->where('classification_status', TransactionClassificationStatus::UNCLASSIFIED->value)
            ->where('amount_minor', '>', 0)
            ->groupBy('financial_transactions.currency_code')
            ->get([
                'financial_transactions.currency_code',
                DB::raw('count(*) as rows_count'),
                DB::raw('sum(amount_minor) as total'),
            ]);

        $count = 0;
        $totals = [];

        foreach ($unclassified as $row) {
            $count += (int) $row->rows_count;
            $totals[] = [
                'currency_code' => (string) $row->currency_code,
                'total_minor' => (int) $row->total,
            ];
        }

        // Asked of the rule rather than restated here. This used to run the day/amount/currency
        // grouping itself and report the result, which is the candidate bucket and not a group: a
        // group also has to name one counterparty and draw from more than one import. On real data
        // that was 26 against the duplicates screen's 0.
        $groups = $this->duplicates->count();

        return [
            'unclassified_count' => $count,
            'unclassified_minor' => $totals,
            'duplicate_groups' => $groups,
            // What the two counts above are a share of. Sent rather than derived on the client from
            // `totals`, which is per currency — a completeness figure is about rows, not money.
            'total_count' => $this->base($from, $to)->count(),
        ];
    }

    /**
     * Spending per tag, month by month.
     *
     * Money out only: a tag on an incoming payment is a label on income, and mixing the two into one
     * "total" would be a number that means nothing. Tag names are decrypted once for the taxpayer
     * rather than joined, exactly as the transaction list does it.
     *
     * @return list<array{tag_id: string, name: string, currency_code: string, total_minor: int, months: list<array{month: string, amount_minor: int}>}>
     */
    private function byTag(string $from, string $to): array
    {
        $names = $this->tags->all();
        $rows = $this->base($from, $to)
            ->join('transaction_tags', 'transaction_tags.transaction_id', '=', 'financial_transactions.id')
            ->where('financial_transactions.amount_minor', '<', 0)
            ->groupBy('transaction_tags.tag_id', 'financial_transactions.currency_code', DB::raw("to_char(booked_at, 'YYYY-MM')"))
            ->get([
                'transaction_tags.tag_id',
                'financial_transactions.currency_code',
                DB::raw("to_char(booked_at, 'YYYY-MM') as month"),
                DB::raw('sum(financial_transactions.amount_minor) as total'),
            ]);

        $grouped = [];

        foreach ($rows as $row) {
            $tagId = (string) $row->tag_id;
            $currency = (string) $row->currency_code;
            $key = $tagId . '|' . $currency;

            $grouped[$key] ??= [
                'tag_id' => $tagId,
                'name' => $names[$tagId] ?? '',
                'currency_code' => $currency,
                'total_minor' => 0,
                'months' => [],
            ];

            // Reported as a positive amount spent: a report of outgoings does not need every figure
            // to carry a minus that says what the heading already says.
            $amount = abs((int) $row->total);
            $grouped[$key]['total_minor'] += $amount;
            $grouped[$key]['months'][] = ['month' => (string) $row->month, 'amount_minor' => $amount];
        }

        $result = array_values($grouped);

        usort($result, static fn (array $a, array $b): int => $b['total_minor'] <=> $a['total_minor']);

        foreach ($result as $index => $entry) {
            usort($entry['months'], static fn (array $a, array $b): int => strcmp($a['month'], $b['month']));
            $result[$index] = $entry;
        }

        return $result;
    }

    /**
     * What came in and what went out, per bank.
     *
     * Rows with no bank are gathered under a null id rather than dropped: money typed in by hand
     * before the bank was known is still money, and hiding it would make the totals disagree with
     * the transactions list.
     *
     * @return list<array{bank_id: ?string, name: ?string, currency_code: string, in_minor: int, out_minor: int}>
     */
    private function byBank(string $from, string $to): array
    {
        $rows = $this->base($from, $to)
            ->groupBy('financial_transactions.bank_id', 'financial_transactions.currency_code')
            ->get([
                'financial_transactions.bank_id',
                'financial_transactions.currency_code',
                DB::raw('sum(case when amount_minor > 0 then amount_minor else 0 end) as money_in'),
                DB::raw('sum(case when amount_minor < 0 then -amount_minor else 0 end) as money_out'),
            ]);

        $bankIds = array_values(array_filter(array_map(
            static fn (object $row): ?string => $row->bank_id === null ? null : (string) $row->bank_id,
            $rows->all(),
        )));

        $names = [];

        if ($bankIds !== []) {
            foreach (DB::table('ext_banks')->whereIn('id', $bankIds)->get(['id', 'name']) as $bank) {
                $names[(string) $bank->id] = (string) $bank->name;
            }
        }

        $result = [];

        foreach ($rows as $row) {
            $bankId = $row->bank_id === null ? null : (string) $row->bank_id;

            $result[] = [
                'bank_id' => $bankId,
                'name' => $bankId === null ? null : ($names[$bankId] ?? null),
                'currency_code' => (string) $row->currency_code,
                'in_minor' => (int) $row->money_in,
                'out_minor' => (int) $row->money_out,
            ];
        }

        usort($result, static fn (array $a, array $b): int => ($b['in_minor'] + $b['out_minor']) <=> ($a['in_minor'] + $a['out_minor']));

        return $result;
    }

    /**
     * What each category came to.
     *
     * From the splits, because that is where a category lives — and a split carries its own amount,
     * so a transaction divided between two categories counts correctly in both.
     *
     * @return list<array{category_code: string, currency_code: string, total_minor: int}>
     */
    private function byCategory(string $from, string $to): array
    {
        $rows = $this->base($from, $to)
            ->join('transaction_splits', 'transaction_splits.transaction_id', '=', 'financial_transactions.id')
            ->groupBy('transaction_splits.category_code', 'financial_transactions.currency_code')
            ->get([
                'transaction_splits.category_code',
                'financial_transactions.currency_code',
                DB::raw('sum(transaction_splits.amount_minor) as total'),
            ]);

        $result = [];

        foreach ($rows as $row) {
            $result[] = [
                'category_code' => (string) $row->category_code,
                'currency_code' => (string) $row->currency_code,
                'total_minor' => (int) $row->total,
            ];
        }

        usort($result, static fn (array $a, array $b): int => abs($b['total_minor']) <=> abs($a['total_minor']));

        return $result;
    }

    /**
     * The transactions every report reads: this taxpayer's, in the period, excluding the rows that
     * are not payments anybody made.
     *
     * Scoped by an explicit `where` rather than a model: these are aggregates over hundreds of rows,
     * and loading Eloquent models to sum them would buy nothing — the same reasoning
     * {@see WalletQuery} states for the balance queries. The subject comes from the tenant context,
     * never from a request parameter.
     */
    private function base(string $from, string $to): \Illuminate\Database\Query\Builder
    {
        return DB::table('financial_transactions')
            ->where('financial_transactions.tax_subject_id', $this->tenant->currentTenantId())
            ->whereDate('booked_at', '>=', $from)
            ->whereDate('booked_at', '<=', $to)
            ->whereNotIn(
                'account_id',
                DB::table('financial_accounts')
                    ->where('tax_subject_id', $this->tenant->currentTenantId())
                    ->where('kind', AccountKind::CASH->value)
                    ->select('id'),
            )
            /*
             * A transfer is money moving between the taxpayer's own places, so it is neither income
             * nor spending whoever recorded it.
             *
             * This used to exclude only the rows this application writes itself, which meant a
             * statement's own deposit movements were counted. One imported year read as $200,719 in
             * and $200,719 out, because a $100,000 deposit matured and was re-constituted twice and
             * each leg counted on both sides — a year that earned $87.92 in interest, reported as
             * half a million dollars of activity. Marking those rows as transfers did nothing,
             * because the exclusion also demanded they be ours.
             */
            ->whereNot(static function ($query): void {
                $query->whereExists(static function ($splits): void {
                    $splits->from('transaction_splits')
                        ->whereColumn('transaction_splits.transaction_id', 'financial_transactions.id')
                        ->where('category_code', DepositMovements::TRANSFER);
                });
            });
    }
}
