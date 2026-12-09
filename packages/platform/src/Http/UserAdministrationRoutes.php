<?php

declare(strict_types=1);

namespace Kern\Platform\Http;

use Illuminate\Support\Facades\Route;
use Kern\Platform\Http\Controllers\Admin\CreateUserController;
use Kern\Platform\Http\Controllers\Admin\EraseUserController;
use Kern\Platform\Http\Controllers\Admin\ImpersonationController;
use Kern\Platform\Http\Controllers\Admin\RemoveUserAvatarController;
use Kern\Platform\Http\Controllers\Admin\ShowAccessCatalogueController;
use Kern\Platform\Http\Controllers\Admin\UpdateUserRolesController;
use Kern\Platform\Http\Controllers\Admin\UpdateUserStatusController;

/**
 * User administration: the permission catalogue, and opening accounts, changing their roles, suspending, erasing
 * and acting as them. The platform ships the controllers and registers no route for them itself — like
 * {@see \Kern\Companies\Http\CompaniesRoutes} — because whether an installation administers people at all is the
 * product's decision: TaxOS does, for the people who work in it; a company register alone has its operator, made
 * on the server, and programs with API keys, and no one else to administer. The application mounts this inside
 * its own prefix (`v1/admin`) and gate (signed in, in the right workspace):
 *
 *     Route::prefix('v1/admin')->middleware(['auth:web', 'workspace:taxos'])->group(fn () => UserAdministrationRoutes::register());
 *
 * The list of accounts (`GET users`) is the application's own, mounted beside it: it reports memberships, and what
 * a membership is belongs to the application.
 */
final class UserAdministrationRoutes
{
    public static function register(): void
    {
        Route::middleware('permission:users.view')->group(function (): void {
            Route::get('access', ShowAccessCatalogueController::class);
        });

        // `verify-recent` on each mutating route, not on the group: these acts — minting an account with a
        // password, changing roles, suspending, erasing, impersonating — are the most powerful in the
        // installation, and a stolen or walked-away admin session must not reach them on a cookie alone. Marked
        // per route rather than on the group so a read like avatar removal is never swept in, and so a route
        // added later must opt in deliberately.
        Route::middleware('permission:users.manage')->group(function (): void {
            Route::post('users', CreateUserController::class)->middleware('verify-recent');
            // Removal only — choosing a face is the account holder's own, on `v1/me/avatar`.
            Route::delete('users/{user}/avatar', RemoveUserAvatarController::class);
            Route::put('users/{user}/roles', UpdateUserRolesController::class)->middleware('verify-recent');
            Route::put('users/{user}/status', UpdateUserStatusController::class)->middleware('verify-recent');
            // Erasing a person and acting as one are not role changes: both check SUPER_ADMIN themselves, on
            // top of the `users.manage` permission this group already requires.
            Route::delete('users/{user}', EraseUserController::class)->middleware('verify-recent');
            Route::post('users/{user}/impersonate', [ImpersonationController::class, 'start'])->middleware('verify-recent');
        });
    }
}
