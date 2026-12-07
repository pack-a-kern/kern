<?php

declare(strict_types=1);

namespace Kern\Companies\Access\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Kern\Companies\Access\Models\Account;
use Kern\Companies\Access\Models\ApiKey;
use Kern\Companies\Config\CompaniesConfig;
use Symfony\Component\HttpFoundation\Response;

/**
 * The API key a request presents — `Authorization: Bearer <id>|<secret>` — and the account it belongs to
 * (ADR 0033 §6). A missing, unknown or revoked key, or one of a blocked account, is answered 401 with
 * the same words each time, so the answer never tells which it was. The account, with its plan, is handed on
 * as the request attribute {@see self::ACCOUNT} for {@see MeterApiUsage}.
 *
 * Refused keys are counted per address, and past `COMPANIES_API_FAILED_KEYS_PER_MINUTE` the address is answered
 * 429 before any lookup: a secret cannot be guessed, but each try would otherwise cost the database a read.
 */
final readonly class AuthenticateApiKey
{
    public const string ACCOUNT = 'companies.account';

    /** `last_used_at` is written at most this often per key, not on every request. */
    private const int TOUCH_EVERY_SECONDS = 60;

    private const int MINUTE = 60;

    public function __construct(private RateLimiter $limiter, private CompaniesConfig $config)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $failures = 'companies-api-refused:' . $request->ip();

        if ($this->limiter->tooManyAttempts($failures, $this->config->api->failedKeysPerMinute)) {
            $retryAfter = $this->limiter->availableIn($failures);

            return new JsonResponse(
                ['message' => 'Too many requests with an invalid API key. Try again in ' . $retryAfter . ' seconds.'],
                429,
                ['Retry-After' => (string) $retryAfter],
            );
        }

        $presented = $request->bearerToken();
        $key = $presented === null ? null : ApiKey::findToken($presented);
        $account = $key === null ? null : Account::query()->with('plan')->find($key->tokenable_id);

        if ($key === null || $account === null || $account->isBlocked()) {
            $this->limiter->hit($failures, self::MINUTE);

            return new JsonResponse(['message' => 'A valid API key is required.'], 401, ['WWW-Authenticate' => 'Bearer']);
        }

        $this->touch($key);

        $request->attributes->set(self::ACCOUNT, $account);

        return $next($request);
    }

    /**
     * Notes the key's use, at most once a minute: one conditional statement, so a burst of requests writes the row
     * once rather than each one that read it stale — and `last_used_at` only, not `updated_at`.
     */
    private function touch(ApiKey $key): void
    {
        $now = Carbon::now();

        if ($key->last_used_at !== null && $key->last_used_at->diffInSeconds($now) < self::TOUCH_EVERY_SECONDS) {
            return;
        }

        ApiKey::query()->whereKey($key->getKey())
            ->where(static fn (Builder $query) => $query->whereNull('last_used_at')
                ->orWhere('last_used_at', '<=', $now->copy()->subSeconds(self::TOUCH_EVERY_SECONDS)))
            ->toBase()
            ->update(['last_used_at' => $now]);
    }
}
