<?php

declare(strict_types=1);

namespace Tests\Feature\Companies\CompanyRegisterTest;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Queries\SourceStatus;
use Kern\Platform\Identity\Models\User;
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
 * The company register screen is a super administrator's: `operations.run`, which ADMIN does not hold.
 */
it('opens the company register to a super administrator and refuses an administrator', function (): void {
    $this->actingAs(userWithRole('ADMIN'))->get('/admin/companies')->assertForbidden();
    $this->actingAs(userWithRole('SUPER_ADMIN'))->get('/admin/companies')->assertOk();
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
        ->and(count(DB::getQueryLog()))->toBeLessThanOrEqual(3);
});

/*
 * The package's endpoints, mounted in routes/api.php: lookups for any signed-in account within a budget,
 * the status for a super administrator only.
 */
it('serves company lookups only to a signed-in account', function (): void {
    $this->getJson('/api/v1/companies/43314643')->assertUnauthorized();
    $this->getJson('/api/v1/companies?q=nordis')->assertUnauthorized();

    $this->actingAs(userWithRole('ADMIN'))->getJson('/api/v1/companies/43314643')->assertNotFound();
});

it('serves the ingestion status to a super administrator, refusing an administrator and a guest', function (): void {
    $this->getJson('/api/v1/companies/status')->assertUnauthorized();
    $this->actingAs(userWithRole('ADMIN'))->getJson('/api/v1/companies/status')->assertForbidden();
    $this->actingAs(userWithRole('ADMIN'))->get('/api/v1/companies/status/runs/' . Str::uuid() . '/evidence')->assertForbidden();
    $this->actingAs(userWithRole('SUPER_ADMIN'))->getJson('/api/v1/companies/status')->assertOk();
});

it('holds an account to its lookup budget', function (): void {
    config(['company_lookups.rate_limits.per_user' => ['max_attempts' => 2, 'decay_seconds' => 60]]);
    $user = userWithRole('ADMIN');

    $this->actingAs($user)->getJson('/api/v1/companies/1')->assertNotFound();
    $this->actingAs($user)->getJson('/api/v1/companies/2')->assertNotFound();
    $this->actingAs($user)->getJson('/api/v1/companies/3')->assertTooManyRequests();
});

/*
 * The public, read-only mount: no account, a budget per visitor's address, the sizes but never the status.
 */
it('serves the public lookups and the summary to anyone, and never the ingestion status', function (): void {
    $this->getJson('/api/v1/public/companies/43314643')->assertNotFound();   // reached, no such company
    $this->getJson('/api/v1/public/companies?caen=4110')->assertOk();

    $this->getJson('/api/v1/public/companies/summary')
        ->assertOk()
        ->assertJsonStructure(['tables' => ['companies', 'procurement', 'direct_acquisitions', 'payers'], 'tables_estimated'])
        ->assertJsonMissingPath('sources');

    $this->getJson('/api/v1/public/companies/status')->assertNotFound();
    $this->get('/api/v1/public/companies/status/runs/' . Str::uuid() . '/evidence')->assertNotFound();
});

it('holds each visitor address to its own public budget', function (): void {
    config(['company_lookups.rate_limits.public_per_ip' => ['max_attempts' => 2, 'decay_seconds' => 60]]);

    $this->getJson('/api/v1/public/companies/1')->assertNotFound();
    $this->getJson('/api/v1/public/companies/2')->assertNotFound();
    $this->getJson('/api/v1/public/companies/3')->assertTooManyRequests();

    // Another address has its own.
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])->getJson('/api/v1/public/companies/4')->assertNotFound();
});
