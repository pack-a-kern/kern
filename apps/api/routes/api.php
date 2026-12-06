<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Admin\ShowUsersController;
use App\Http\Controllers\Api\V1\Documents\CreateTransactionFromDocumentController;
use App\Http\Controllers\Api\V1\Settings\ShowPlatformDataController;
use Illuminate\Support\Facades\Route;
use Kern\Companies\Http\CompaniesRoutes;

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
Route::prefix('v1/subjects/{subject}')->middleware(['auth:web', 'tax-subject'])->group(function (): void {
    Route::post('documents/{document}/transaction', CreateTransactionFromDocumentController::class);
});

/*
 * The two administrative endpoints that compose a package's facts with this product's.
 *
 * `kern/platform` ships the rest of `v1/admin` and `v1/settings` itself. These two do not belong to
 * it: one reports how many `subject_memberships` hold each tenant role, the other reports how fresh
 * the BNR rates and the legislation index are. Both are questions about a taxpayer's world, which
 * the platform deliberately knows nothing about. Same permissions as the routes they sit beside.
 */
Route::middleware(['auth:web', 'permission:users.view'])
    ->get('v1/admin/users', ShowUsersController::class);

Route::middleware(['auth:web', 'permission:system.settings.view'])
    ->get('v1/settings/platform-data', ShowPlatformDataController::class);

/*
 * The company register — `kern/companies` ships the controllers and registers no route itself, since it
 * runs without this platform's accounts and permissions too. This is where they meet: the lookups for any
 * signed-in account, held to a per-account budget; the ingestion status, which names evidence storage
 * keys and run messages, for a super administrator only (`operations.run`, which ADMIN does not hold).
 */
Route::prefix('v1/companies')->middleware(['auth:web'])->group(function (): void {
    Route::middleware('permission:operations.run')->group(static fn () => CompaniesRoutes::status());
    Route::middleware('throttle:company-lookups-per-user')->group(static fn () => CompaniesRoutes::lookups());
});

/*
 * The same register, open to anyone and read-only — the public procurement site reads it. Everything here is
 * open data already (ONRC, the Ministry of Finance, SEAP), so no account is asked for; each visitor's address
 * is held to its own budget instead. The summary gives the table sizes alone; the ingestion status — runs,
 * messages, evidence keys — is not mounted here.
 */
Route::prefix('v1/public/companies')->middleware('throttle:company-lookups-public')->group(function (): void {
    CompaniesRoutes::summary();
    CompaniesRoutes::lookups();
});
