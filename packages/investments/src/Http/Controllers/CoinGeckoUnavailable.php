<?php

declare(strict_types=1);

namespace Kern\Investments\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * CoinGecko did not answer, or not as asked. 503, not the 502 a gateway would say: a proxy in front swaps
 * an origin's 502 for a page of its own, and this message would never arrive. The failure is logged by its
 * kind alone — its text names the address asked, and that holds a person's words — and never forwarded.
 */
final class CoinGeckoUnavailable
{
    public static function answer(Throwable $failure): JsonResponse
    {
        Log::warning('A CoinGecko lookup failed.', ['failure' => $failure::class]);

        return response()->json(['message' => 'CoinGecko did not answer; try again later.', 'reason' => 'COINGECKO_UNAVAILABLE'], 503);
    }
}
