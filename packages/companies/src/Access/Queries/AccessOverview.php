<?php

declare(strict_types=1);

namespace Kern\Companies\Access\Queries;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Kern\Companies\Access\Models\Account;
use Kern\Companies\Access\Models\ApiKey;
use Kern\Companies\Access\Models\Plan;

/**
 * What the admin's API access screen shows (ADR 0033 §6): the plans with how many accounts are on each, and the
 * accounts with their plan, key count and requests today and over the usage window. A fixed number of queries
 * whatever the number of accounts — the counts are grouped, never read per row. A key's secret is never read.
 */
final readonly class AccessOverview
{
    /** The usage columns' window, in days, today included. */
    public const int USAGE_DAYS = 30;

    public function __construct(private ConnectionInterface $db)
    {
    }

    /** @return array{plans: list<array<string, mixed>>, accounts: list<array<string, mixed>>, usageDays: int} */
    public function overview(): array
    {
        $plans = Plan::query()->withCount('accounts')->orderByDesc('is_default')->orderBy('name')->get();
        $accounts = Account::query()->with('plan:id,name')->orderBy('name')->get();
        $keys = ApiKey::query()->where('tokenable_type', (new Account())->getMorphClass())
            ->selectRaw('tokenable_id, count(*) as keys')->groupBy('tokenable_id')->pluck('keys', 'tokenable_id');
        $usage = $this->usageByAccount();

        return [
            'plans' => array_values($plans->map(static fn (Plan $plan): array => [
                ...self::planRow($plan),
                'accounts' => self::count($plan->getAttribute('accounts_count')),
            ])->all()),
            'accounts' => array_values($accounts->map(static fn (Account $account): array => [
                ...self::accountRow($account),
                'keys' => self::count($keys[$account->id] ?? 0),
                'requestsToday' => $usage[$account->id]['today'] ?? 0,
                'requestsWindow' => $usage[$account->id]['window'] ?? 0,
            ])->all()),
            'usageDays' => self::USAGE_DAYS,
        ];
    }

    /**
     * The account's usage counted by the server's calendar, not the browser's: "today" is the day the limits and
     * the counter use. Day by day over the window — every day, a quiet one as 0, so a chart draws it as a gap
     * in use rather than skipping it — from one read of the usage key. With the plans, which its edit form offers.
     *
     * @return array{account: array<string, mixed>, keys: list<array<string, mixed>>, plans: list<array<string, mixed>>, requestsToday: int, requestsWindow: int, usageDays: int, usageByDay: list<array{day: string, requests: int}>}
     */
    public function account(Account $account): array
    {
        $account->loadMissing('plan:id,name');
        $days = $this->usageByDay($account->id);

        return [
            'plans' => array_values(Plan::query()->orderByDesc('is_default')->orderBy('name')->get()
                ->map(static fn (Plan $plan): array => self::planRow($plan))->all()),
            'requestsToday' => $days[array_key_last($days)]['requests'],
            'requestsWindow' => array_sum(array_column($days, 'requests')),
            'usageDays' => self::USAGE_DAYS,
            'usageByDay' => $days,
            'account' => self::accountRow($account),
            'keys' => array_values($account->tokens()->orderByDesc('created_at')->get(['id', 'name', 'last_used_at', 'created_at'])
                ->map(static fn (ApiKey $key): array => [
                    'id' => $key->id,
                    'name' => $key->name,
                    'lastUsedAt' => $key->last_used_at?->toIso8601String(),
                    'createdAt' => $key->created_at->toIso8601String(),
                ])->all()),
        ];
    }

    /** @return array<string, mixed> */
    public static function planRow(Plan $plan): array
    {
        return [
            'id' => $plan->id,
            'name' => $plan->name,
            'monthlyPriceBani' => $plan->monthly_price_bani,
            'requestsPerMinute' => $plan->requests_per_minute,
            'requestsPerDay' => $plan->requests_per_day,
            'keysPerAccount' => $plan->keys_per_account,
            'isDefault' => $plan->is_default,
        ];
    }

    /** @return array<string, mixed> */
    private static function accountRow(Account $account): array
    {
        return [
            'id' => $account->id,
            'kind' => $account->kind->value,
            'name' => $account->name,
            'plan' => ['id' => $account->plan->id, 'name' => $account->plan->name],
            'blockedAt' => $account->blocked_at?->toIso8601String(),
            'createdAt' => $account->created_at->toIso8601String(),
        ];
    }

    /**
     * One account's requests on each day of the window, oldest first, today last.
     *
     * @return non-empty-list<array{day: string, requests: int}>
     */
    private function usageByDay(string $accountId): array
    {
        $counted = $this->db->table('companies_api_usage')
            ->where('account_id', $accountId)
            ->where('day', '>=', $this->windowStart())
            ->get(['day', 'requests'])
            // A date column comes back as `Y-m-d` from one driver and with a time from another.
            ->mapWithKeys(static fn (object $row): array => [substr((string) $row->day, 0, 10) => self::count($row->requests)])
            ->all();
        $days = [];

        for ($offset = self::USAGE_DAYS - 1; $offset >= 0; $offset--) {
            $day = Carbon::today()->subDays($offset)->toDateString();
            $days[] = ['day' => $day, 'requests' => $counted[$day] ?? 0];
        }

        return $days;
    }

    /** @return array<string, array{today: int, window: int}> every account's */
    private function usageByAccount(): array
    {
        $today = Carbon::today()->toDateString();

        return $this->db->table('companies_api_usage')
            ->where('day', '>=', $this->windowStart())
            ->groupBy('account_id')
            ->selectRaw('account_id, sum(case when day = ? then requests else 0 end) as today, sum(requests) as total', [$today])
            ->get()
            ->mapWithKeys(static fn (object $row): array => [(string) $row->account_id => ['today' => (int) $row->today, 'window' => (int) $row->total]])
            ->all();
    }

    /** A count as the database returns it — an int, or a numeric string on some drivers. */
    private static function count(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function windowStart(): string
    {
        return Carbon::today()->subDays(self::USAGE_DAYS - 1)->toDateString();
    }
}
