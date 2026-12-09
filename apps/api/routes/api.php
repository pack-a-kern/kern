<?php

declare(strict_types=1);

use App\Companies\KeyApiReference;
use App\Http\Controllers\Api\V1\Admin\ShowUsersController;
use App\Http\Controllers\Api\V1\Documents\CreateTransactionFromDocumentController;
use App\Http\Controllers\Api\V1\Settings\ShowPlatformDataController;
use App\Workspaces\InstalledWorkspaces;
use App\Workspaces\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Route;
use Kern\Companies\CompaniesModule;
use Kern\Companies\Http\CompaniesRoutes;
use Kern\Platform\Http\UserAdministrationRoutes;

/*
|--------------------------------------------------------------------------
| The application's own API
|--------------------------------------------------------------------------
|
| Almost nothing. Every endpoint this product serves is shipped by the package that owns it —
| `kern/platform` for identity and settings, `kern/audit`, `kern/documents`, `kern/legislation`,
| `kern/tax-romania` — each loading its own routes at `config('kern.routing')`.
|
| What is left here is what belongs to no single package: the endpoints that compose two packages' facts,
| and those of a standalone package (`kern/companies`) placed behind this platform's own access rules —
| joining the pieces is the one thing an application is for. Wrapped in the `web` middleware
| group by `bootstrap/app.php`, not Laravel's stateless `api` group: authentication here is a
| session cookie.
*/

/*
 * A reviewed document becomes a wallet transaction that keeps it as evidence. A person does this, so
 * the figures are the ones they saw and agreed to. Not in `kern/documents`, because a transaction is
 * Wallet's, and not in `kern/tax-romania`, because a document is Documents' — a package cannot reach
 * into another, and this is exactly the seam between them.
 */
$workspaces = app(InstalledWorkspaces::class);

if ($workspaces->has(Workspace::TaxOs)) {
    Route::prefix('v1/subjects/{subject}')->middleware(['auth:web', 'tax-subject'])->group(function (): void {
        Route::post('documents/{document}/transaction', CreateTransactionFromDocumentController::class);
    });
}

/*
 * The two administrative endpoints that compose a package's facts with this product's.
 *
 * `kern/platform` ships the rest of `v1/admin` and `v1/settings` itself. These two do not belong to
 * it: one reports how many `subject_memberships` hold each tenant role, the other reports how fresh
 * the BNR rates and the legislation index are. Both are questions about a taxpayer's world, which
 * the platform deliberately knows nothing about. Same permissions as the routes they sit beside.
 */
/*
 * The people who work in TaxOS, and their roles (the list composes memberships, so it is this application's;
 * the rest is the platform's). Only where TaxOS is installed, and only from inside it: a company register has
 * an operator, made on the server (`kern:admin:create`), and programs with API keys — no one to administer.
 * Asked from the register, these answer that they belong to TaxOS (`workspace:`).
 */
if ($workspaces->has(Workspace::TaxOs)) {
    Route::prefix('v1/admin')->middleware(['auth:web', 'workspace:' . Workspace::TaxOs->value])->group(function (): void {
        Route::middleware('permission:users.view')->get('users', ShowUsersController::class);
        UserAdministrationRoutes::register();
    });
}

// How fresh TaxOS's data is (the BNR rates, the laws): only where TaxOS is installed.
if ($workspaces->has(Workspace::TaxOs)) {
    Route::middleware(['auth:web', 'permission:system.settings.view'])
        ->get('v1/settings/platform-data', ShowPlatformDataController::class);
}

/*
 * The company register — `kern/companies` ships the controllers and registers no route itself, since it
 * runs without this platform's accounts and permissions too. This is where they meet, and only where the
 * register is installed (`KERN_WORKSPACES`, ADR 0034): elsewhere none of these paths exists. Inside, everything is
 * `companies.view`, and API access `companies.manage` — both held by SUPER_ADMIN alone, so no other role
 * learns the register is there. The lookups keep a per-account budget, a stolen session walking CUIs being
 * what it bounds. Programs read the same lookups with an API key, outside the web group: routes/companies-api.php.
 */
if ($workspaces->has(Workspace::Companies)) {
    Route::prefix('v1/companies')->middleware(['conceal-without:' . CompaniesModule::PERMISSION_VIEW, 'auth:web'])->group(function (): void {
        CompaniesRoutes::status();
        Route::middleware('conceal-without:' . CompaniesModule::PERMISSION_MANAGE)->group(static function (): void {
            CompaniesRoutes::access();
            // The key API described from its own routes and docblocks (`App\Companies\KeyApiReference`).
            Route::get('access/reference', static fn (KeyApiReference $reference): JsonResponse => new JsonResponse([
                'origin' => rtrim(url('/'), '/'),
                'groups' => $reference->groups(),
            ]));
            // A key is a credential: making one, or changing who holds them, asks for the password or code again.
            Route::middleware(['verify-recent', 'throttle:operator-calls-per-user'])->group(static fn () => CompaniesRoutes::accessChanges());
        });
        Route::middleware('throttle:company-lookups-per-user')->group(static fn () => CompaniesRoutes::lookups());
    });
}
