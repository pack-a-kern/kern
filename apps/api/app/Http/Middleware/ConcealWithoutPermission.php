<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Access\Authorizable;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `conceal-without:<permission>` — a route that, to anyone without the permission, does not exist: 404, where
 * `permission:` would answer 403 and so confirm it is there.
 *
 * For a module whose very presence is not everyone's business (companies, ADR 0033): with it switched off its
 * paths are 404, so a 403 while it is on would tell an ADMIN the switch's state. The task screens answer the
 * same way for the module's tasks (`TaskModules`). Placed before `auth:` too, so a signed-out caller learns no
 * more than a signed-in one.
 */
final class ConcealWithoutPermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();

        abort_unless($user instanceof Authorizable && $user->can($permission), 404);

        return $next($request);
    }
}
