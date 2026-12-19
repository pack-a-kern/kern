<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Observability\RequestQueries;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * A request slower than `LOG_SLOW_REQUEST_MS` is written to the log: its route as declared, its status, its
 * time, and the database's share of it — how many queries, and how long they took together. What is left is
 * the rest: PHP, the key service unwrapping a taxpayer's key, a call out. Off at 0, the default.
 *
 * The route's template, never the address: an address carries a taxpayer's id, and the query string what a
 * person searched for. Nothing of the request's content is written.
 */
final readonly class LogSlowRequests
{
    public function __construct(
        private RequestQueries $queries,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $threshold = config()->integer('logging.slow_requests.threshold_ms');

        if ($threshold <= 0) {
            /** @var Response */
            return $next($request);
        }

        $started = hrtime(true);
        /** @var Response $response */
        $response = $next($request);
        $elapsed = (hrtime(true) - $started) / 1e6;

        if ($elapsed >= $threshold) {
            Log::warning('Slow request', [
                'method' => $request->method(),
                'route' => $request->route()?->uri() ?? 'unmatched',
                'status' => $response->getStatusCode(),
                'total_ms' => round($elapsed, 1),
                'db_ms' => round($this->queries->milliseconds(), 1),
                'queries' => $this->queries->count(),
            ]);
        }

        return $response;
    }
}
