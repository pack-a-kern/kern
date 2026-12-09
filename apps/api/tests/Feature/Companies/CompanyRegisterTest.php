<?php

declare(strict_types=1);

namespace Tests\Feature\Companies\CompanyRegisterTest;

use App\Workspaces\ActiveWorkspace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Queries\SourceStatus;
use Kern\Platform\Identity\Models\User;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

beforeEach(function (): void {
    Artisan::call('kern:access:sync');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function userWithRole(string $role): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

/*
 * The companies workspace is a super administrator's alone (ADR 0033 §2): `companies.view`, which no other role
 * holds. To an administrator every page of it is not there — 404, as when the module is off, not a 403 that
 * would confirm it is.
 */
it('opens the companies workspace to a super administrator and hides it from an administrator', function (string $path): void {
    $this->actingAs(userWithRole('ADMIN'))->get($path)->assertNotFound();
    // In the register: a page of it opens only there (ADR 0034 §5, tests/Feature/Workspaces).
    $this->actingAs(userWithRole('SUPER_ADMIN'))->withSession([ActiveWorkspace::SESSION_KEY => 'companies'])->get($path)->assertOk();
})->with(['/companies', '/companies/search', '/companies/procurement', '/companies/12345674', '/companies/api-access', '/companies/api-access/reference']);

it('has its imports on the shared Tasks screen, not a page of their own, and its API access at one address', function (): void {
    expect(Route::has('companies.imports'))->toBeFalse()
        ->and(Route::has('companies.access'))->toBeFalse()
        ->and(Route::has('companies.api-access'))->toBeTrue();

    // Concealed before sign-in is asked for: a guest is not told the page exists.
    $this->get('/companies/api-access')->assertNotFound();
});

it('has no company register page under the admin screens any more', function (): void {
    $this->actingAs(userWithRole('SUPER_ADMIN'))->get('/admin/companies')->assertNotFound();
});

/*
 * On Postgres the table sizes are the planner's estimates — `count(*)` reads a table whole, and these
 * hold millions of rows — so the overview stays a fixed handful of queries however much is loaded.
 */
it('reads the overview in a fixed number of queries, the sizes estimated on Postgres', function (): void {
    if (DB::connection()->getDriverName() !== 'pgsql') {
        $this->markTestSkipped('The planner estimate is Postgres-only; the SQLite lane counts exactly.');
    }

    foreach (['onrc', 'siruta', 'caen', 'caen_authorized'] as $index => $source) {
        SourceRun::query()->create([
            'source' => $source, 'status' => 'success', 'rows_written' => 10,
            'started_at' => Carbon::parse('2026-11-01')->addDays($index),
            'finished_at' => Carbon::parse('2026-11-01')->addDays($index)->addMinute(),
        ]);
    }

    DB::enableQueryLog();
    $overview = app(SourceStatus::class)->overview();

    expect($overview['tables_estimated'])->toBeTrue()
        ->and($overview['sources'])->toHaveCount(4)
        ->and($overview['tables'])->toHaveKeys(['companies', 'financials', 'procurement', 'authorized_caen'])
        ->and($overview['tables']['companies'])->toBeGreaterThanOrEqual(0)
        ->and(count(DB::getQueryLog()))->toBeLessThanOrEqual(4); // latest runs, run history, files kept per source, table sizes
});

/*
 * The package's endpoints, mounted in routes/api.php behind a session and `companies.view`.
 */
it('serves company lookups only to a super administrator', function (): void {
    $this->getJson('/api/v1/companies/12345674')->assertNotFound();
    $this->actingAs(userWithRole('ADMIN'))->getJson('/api/v1/companies/12345674')->assertNotFound()->assertJsonMissing(['message' => 'No company with CUI 12345674.']);
    $this->actingAs(userWithRole('ADMIN'))->getJson('/api/v1/companies?q=exemplu')->assertNotFound();

    // Reached: the controller's own answer, not the router's.
    $this->actingAs(userWithRole('SUPER_ADMIN'))->getJson('/api/v1/companies/12345674')
        ->assertNotFound()->assertJsonPath('message', 'No company with CUI 12345674.');
});

it('serves the ingestion status to a super administrator, hiding it from an administrator and a guest', function (): void {
    $this->getJson('/api/v1/companies/status')->assertNotFound();
    $this->actingAs(userWithRole('ADMIN'))->getJson('/api/v1/companies/status')->assertNotFound();
    $this->actingAs(userWithRole('ADMIN'))->get('/api/v1/companies/status/runs/' . Str::uuid() . '/evidence')->assertNotFound();
    $this->actingAs(userWithRole('SUPER_ADMIN'))->getJson('/api/v1/companies/status')->assertOk();
});

it('holds an account to its lookup budget', function (): void {
    config(['company_lookups.rate_limits.per_user' => ['max_attempts' => 2, 'decay_seconds' => 60]]);
    $user = userWithRole('SUPER_ADMIN');

    $this->actingAs($user)->getJson('/api/v1/companies/1')->assertNotFound();
    $this->actingAs($user)->getJson('/api/v1/companies/2')->assertNotFound();
    $this->actingAs($user)->getJson('/api/v1/companies/3')->assertTooManyRequests();
});

/*
 * The anonymous API is gone (ADR 0033 §6): programs read with a key, at /api/v1/data — see ApiAccessTest.
 */
it('no longer answers the anonymous public API', function (): void {
    $this->getJson('/api/v1/public/companies/12345674')->assertNotFound();
    $this->getJson('/api/v1/public/companies/summary')->assertNotFound();
});

/*
 * What the shell draws from is only what the installation declares: a grant of a permission that no longer
 * exists in the catalogue — a module switched off — draws nothing.
 */
it('shares only declared permissions with the interface', function (): void {
    $user = userWithRole('SUPER_ADMIN');
    $ghost = Permission::query()->create(['name' => 'ghost.view', 'guard_name' => 'web']);
    $user->givePermissionTo($ghost);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->actingAs($user)->withSession([ActiveWorkspace::SESSION_KEY => 'companies'])->get('/companies')->assertOk()->assertInertia(
        static fn (AssertableInertia $page) => $page->where(
            'auth.user.permissions',
            static fn (Collection $permissions): bool => ! $permissions->contains('ghost.view') && $permissions->contains('companies.view'),
        ),
    );
});
