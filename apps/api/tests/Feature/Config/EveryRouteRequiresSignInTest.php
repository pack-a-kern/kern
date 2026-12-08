<?php

declare(strict_types=1);

use App\Companies\KeyApiReference;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Laravel\Horizon\Http\Middleware\Authenticate as HorizonAuthenticate;

/**
 * Every route asks who is calling, unless it is named below as public.
 *
 * Each package brings its own routes and its own `auth:web` (PackageRoutes mounts them; it does not add
 * sign-in, since a login route cannot require it). So a package that forgot it on one route would serve
 * that route to anyone, and only that package's own tests could have noticed. This one looks at every
 * route the application has — every workspace installed (phpunit.xml) — and accepts three ways of asking:
 * a session (`auth`, `auth:web`), the company register's API key, and Horizon's own gate.
 *
 * A route is public only by being written here, with the reason. A public route that stops existing fails
 * too, so the list cannot keep a door open for a route added later at the same address.
 */
const SIGNIN_GUARDED_BY_LARAVEL = 'GET|POST broadcasting/auth';

const SIGNIN_PUBLIC_ROUTES = [
    // The landing page: a signed-in person is sent to their workspace, anyone else to login or home.
    'GET /',
    'GET login',
    // Signing in. Each is throttled by its own named limiter (checked below).
    'POST api/v1/auth/login',
    'POST api/v1/auth/mfa/challenge',
    'POST api/v1/auth/passkeys/login',
    'POST api/v1/auth/passkeys/login/options',
    // Refused unless an administrator opened registration (RegistrationController, RegistrationPolicy).
    'POST api/v1/auth/register',
    // Laravel answers 403 itself to anyone not signed in, before any channel is authorised.
    SIGNIN_GUARDED_BY_LARAVEL,
    // A browser sends CSP violation reports without credentials; throttled.
    'POST csp-report',
    // The container health probe: says only that the process answers.
    'GET up',
];

function signInRouteKey(RoutingRoute $route): string
{
    return implode('|', array_values(array_diff($route->methods(), ['HEAD']))) . ' ' . $route->uri();
}

/** @return array<string, RoutingRoute> every route of the application, by method and address */
function signInRoutesByKey(): array
{
    $routes = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        $routes[signInRouteKey($route)] = $route;
    }

    return $routes;
}

function signInAsked(RoutingRoute $route): bool
{
    foreach ($route->gatherMiddleware() as $middleware) {
        if (! is_string($middleware)) {
            continue;
        }

        if ($middleware === 'auth' || str_starts_with($middleware, 'auth:')
            || str_starts_with($middleware, Illuminate\Auth\Middleware\Authenticate::class)
            || $middleware === HorizonAuthenticate::class) {
            return true;
        }
    }

    return KeyApiReference::keyed($route);
}

it('asks who is calling on every route that is not named public', function (): void {
    $open = array_keys(array_filter(
        signInRoutesByKey(),
        static fn (RoutingRoute $route, string $key): bool => ! signInAsked($route) && ! in_array($key, SIGNIN_PUBLIC_ROUTES, true),
        ARRAY_FILTER_USE_BOTH,
    ));

    expect($open)->toBe([]);
});

it('names only public routes that exist, and that do not already ask', function (): void {
    $routes = signInRoutesByKey();

    foreach (SIGNIN_PUBLIC_ROUTES as $key) {
        expect($routes)->toHaveKey($key);
        expect(signInAsked($routes[$key]))->toBeFalse("{$key} asks who is calling; take it off the public list");
    }
});

it('throttles every public route that takes a POST, bar the one Laravel guards itself', function (): void {
    $routes = signInRoutesByKey();

    foreach (SIGNIN_PUBLIC_ROUTES as $key) {
        if (! str_contains(explode(' ', $key)[0], 'POST') || $key === SIGNIN_GUARDED_BY_LARAVEL) {
            continue;
        }

        $throttled = array_filter(
            $routes[$key]->gatherMiddleware(),
            static fn (mixed $middleware): bool => is_string($middleware) && str_starts_with($middleware, 'throttle:'),
        );

        expect($throttled)->not->toBeEmpty("{$key} is public and not throttled");
    }
});

it('has routes from every workspace to check in the first place', function (): void {
    // A filter that stopped matching would make the assertions above pass by examining nothing.
    $routes = array_keys(signInRoutesByKey());

    expect(count($routes))->toBeGreaterThan(250)
        ->and(array_filter($routes, static fn (string $route): bool => str_contains($route, 'api/v1/subjects/')))->not->toBeEmpty()
        ->and(array_filter($routes, static fn (string $route): bool => str_contains($route, 'companies')))->not->toBeEmpty();
});
