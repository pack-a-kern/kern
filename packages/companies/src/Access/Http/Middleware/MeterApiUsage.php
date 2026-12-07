<?php

declare(strict_types=1);

namespace Kern\Companies\Access\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Kern\Companies\Access\Models\Account;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Holds an account to its plan — requests a minute and a calendar day, each unlimited when the plan says null —
 * and counts what it was answered, per day, for the admin's usage columns (ADR 0033 §6). Runs after
 * {@see AuthenticateApiKey}, which names the account.
 *
 * - **The day is the calendar day** (the application's time zone), the same day the admin's *today* column and
 *   `companies_api_usage.day` count, so what is shown is what is enforced. Its counter is named by the date and
 *   lasts until midnight.
 * - **Counted first, then compared**: the cache's increment is atomic, so a burst of parallel requests cannot
 *   all read "one left" and all pass.
 * - A request over a limit is answered 429 with Retry-After and is not added to the usage. Every request let
 *   through is, whatever it is answered — a lookup of a company that is not there still costs one.
 */
final readonly class MeterApiUsage
{
    private const int MINUTE = 60;

    public function __construct(private RateLimiter $limiter, private ConnectionInterface $db)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $account = $request->attributes->get(AuthenticateApiKey::ACCOUNT);

        if (! $account instanceof Account) {
            throw new LogicException('MeterApiUsage runs after AuthenticateApiKey.');
        }

        $now = Carbon::now();
        $today = $now->toDateString();

        $windows = [
            ['companies-api:' . $account->id . ':minute', $account->plan->requests_per_minute, self::MINUTE],
            ['companies-api:' . $account->id . ':day:' . $today, $account->plan->requests_per_day, max(1, (int) $now->diffInSeconds($now->copy()->endOfDay()) + 1)],
        ];

        foreach ($windows as [$name, $limit, $seconds]) {
            if ($limit !== null && $this->limiter->hit($name, $seconds) > $limit) {
                $retryAfter = $this->limiter->availableIn($name);

                return new JsonResponse(
                    ['message' => 'The plan\'s limit is reached. Try again in ' . $retryAfter . ' seconds.'],
                    429,
                    ['Retry-After' => (string) $retryAfter],
                );
            }
        }

        // One row per account and day, counted up in place — no read before the write.
        $this->db->table('companies_api_usage')->upsert(
            [['account_id' => $account->id, 'day' => $today, 'requests' => 1]],
            ['account_id', 'day'],
            ['requests' => $this->db->raw('companies_api_usage.requests + 1')],
        );

        return $next($request);
    }
}
