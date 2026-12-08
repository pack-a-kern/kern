<?php

declare(strict_types=1);

use App\Workspaces\InstalledWorkspaces;
use App\Workspaces\Workspace;
use Illuminate\Support\Facades\Route;
use Kern\Companies\Http\CompaniesRoutes;

/*
|--------------------------------------------------------------------------
| The company register, read by programs with an API key (ADR 0033 §6)
|--------------------------------------------------------------------------
|
| Mounted at /api/v1/data by bootstrap/app.php, outside the web group: a key holder has no session, no cookie
| and no CSRF token, and needs none — `Authorization: Bearer <key>` is the whole credential. The key, its
| account and the account's plan limits are checked by the package's own middleware; keys are made and revoked
| in Companies → API access. Only where the register is installed (`KERN_WORKSPACES`): elsewhere none of these
| paths exists.
|
*/

if (app(InstalledWorkspaces::class)->has(Workspace::Companies)) {
    Route::prefix('companies')->middleware(CompaniesRoutes::API_KEY_MIDDLEWARE)->group(static function (): void {
        CompaniesRoutes::summary();
        CompaniesRoutes::lookups();
    });
}
