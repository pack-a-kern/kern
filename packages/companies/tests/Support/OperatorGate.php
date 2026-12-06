<?php

declare(strict_types=1);

namespace Kern\Companies\Tests\Support;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stands in for the installation's operator check on the status routes: a request that does not say it is
 * an operator is refused. Lets the suite show the status middleware applies to those routes, and only to them.
 */
final class OperatorGate
{
    public const HEADER = 'X-Test-Operator';

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->headers->get(self::HEADER) !== '1') {
            return new Response('', 403);
        }

        return $next($request);
    }
}
