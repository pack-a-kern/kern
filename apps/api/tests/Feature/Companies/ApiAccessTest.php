<?php

declare(strict_types=1);

namespace Tests\Feature\Companies\ApiAccessTest;

use App\Companies\KeyApiReference;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Kern\Companies\Access\Models\Account;
use Kern\Companies\Access\Models\Plan;
use Kern\Companies\Config\CompaniesConfig;
use Kern\Platform\Identity\Models\User;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/*
 * Who may read the company register through its API (ADR 0033 §6): managed by a super administrator behind a
 * fresh re-verification, every change audited and kept from readers who may not see the module; read by a program
 * with a key, statelessly, held to its plan's limits and counted.
 */

beforeEach(function (): void {
    Artisan::call('kern:access:sync');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
});

function withRole(string $role): User
{
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user;
}

/** A super administrator, past the re-verification every change asks for. */
function manager(): User
{
    $user = withRole('SUPER_ADMIN');
    verifySession();

    return $user;
}

/** A string from a decoded answer, asserted to be one. */
function text(mixed $value): string
{
    expect($value)->toBeString();

    return is_string($value) ? $value : '';
}

/** @return array{account: string, secret: string} a service account on `$plan` (the default when null), with a key */
function keyed(TestCase $case, User $manager, ?string $planId = null): array
{
    $planId ??= text(Plan::query()->where('is_default', true)->value('id'));
    $account = text($case->actingAs($manager)->postJson('/api/v1/companies/access/accounts', ['name' => 'Procurement site', 'planId' => $planId])
        ->assertCreated()->json('id'));
    $secret = text($case->actingAs($manager)->postJson("/api/v1/companies/access/accounts/{$account}/keys", ['name' => 'production'])
        ->assertCreated()->assertHeader('Cache-Control', 'no-store, private')->json('secret'));

    // The program has no session: forget the manager's before it calls.
    app('auth')->forgetGuards();

    return ['account' => $account, 'secret' => $secret];
}

it('starts with one default plan, unlimited, named Registered', function (): void {
    $plan = Plan::query()->sole();

    expect($plan->name)->toBe('Registered')
        ->and($plan->is_default)->toBeTrue()
        ->and($plan->requests_per_minute)->toBeNull()
        ->and($plan->requests_per_day)->toBeNull();
});

it('lets only a super administrator see or manage API access', function (): void {
    $this->getJson('/api/v1/companies/access')->assertNotFound();
    $this->actingAs(withRole('ADMIN'))->getJson('/api/v1/companies/access')->assertNotFound();
    $this->actingAs(withRole('ADMIN'))->postJson('/api/v1/companies/access/plans', [])->assertNotFound();

    $this->actingAs(withRole('SUPER_ADMIN'))->getJson('/api/v1/companies/access')
        ->assertOk()->assertJsonPath('plans.0.name', 'Registered')->assertJsonPath('accounts', []);
});

it('asks for the password or code again before any change', function (): void {
    $user = withRole('SUPER_ADMIN');
    // A password to be asked for: an account with no factor at all has nothing to step up with, and the gate
    // rightly lets it by.
    $user->password_hash = Hash::make('correct-horse-battery-staple');
    $user->save();
    forgetVerification();

    $this->actingAs($user)->postJson('/api/v1/companies/access/plans', [
        'name' => 'Partner', 'monthlyPriceBani' => null, 'requestsPerMinute' => 10, 'requestsPerDay' => null, 'keysPerAccount' => null,
    ])->assertForbidden()->assertJsonPath('reason', 'PASSWORD_CONFIRMATION_REQUIRED');

    expect(Plan::query()->count())->toBe(1);
});

it('answers a program holding a key, statelessly, and never shows the secret again', function (): void {
    $manager = manager();
    ['account' => $account, 'secret' => $secret] = keyed($this, $manager);

    expect($secret)->toMatch('/^[0-9a-f-]{36}\|.{40,}$/');
    expect(DB::table('companies_api_keys')->value('token'))->toBe(hash('sha256', explode('|', $secret, 2)[1]));

    $this->withToken($secret)->getJson('/api/v1/data/companies/43314643')->assertNotFound();   // reached: no such company
    $this->withToken($secret)->getJson('/api/v1/data/companies/summary')->assertOk()->assertJsonMissingPath('sources');
    $this->withToken($secret)->getJson('/api/v1/data/companies/status')->assertNotFound();      // the operator's, never a key's
    $this->withToken($secret)->getJson('/api/v1/data/companies/43314643')->assertCookieMissing(text(config('session.cookie')));

    $this->actingAs($manager)->getJson("/api/v1/companies/access/accounts/{$account}")
        ->assertOk()->assertJsonPath('keys.0.name', 'production')->assertJsonMissingPath('keys.0.token')
        ->assertDontSee(explode('|', $secret, 2)[1]);
});

it('refuses a missing, malformed, unknown or tampered key with the same words', function (string $presented): void {
    keyed($this, manager());

    $this->withToken($presented)->getJson('/api/v1/data/companies/43314643')
        ->assertUnauthorized()->assertJsonPath('message', 'A valid API key is required.')->assertHeader('WWW-Authenticate', 'Bearer');
})->with([
    'not our form' => 'abc',
    'not a uuid' => 'not-a-uuid|secret',
    'unknown id' => '01936f4e-0000-7000-8000-000000000000|secret',
    'bare secret' => str_repeat('a', 48),
]);

it('refuses a key once revoked, and every key of a blocked account until it is unblocked', function (): void {
    $manager = manager();
    ['account' => $account, 'secret' => $secret] = keyed($this, $manager);
    $this->withToken($secret)->getJson('/api/v1/data/companies/1')->assertNotFound();

    $this->actingAs($manager)->postJson("/api/v1/companies/access/accounts/{$account}/block")->assertNoContent();
    app('auth')->forgetGuards();
    $this->withToken($secret)->getJson('/api/v1/data/companies/1')->assertUnauthorized();

    $this->actingAs($manager)->deleteJson("/api/v1/companies/access/accounts/{$account}/block")->assertNoContent();
    app('auth')->forgetGuards();
    $this->withToken($secret)->getJson('/api/v1/data/companies/1')->assertNotFound();

    $key = text(DB::table('companies_api_keys')->value('id'));
    $this->actingAs($manager)->deleteJson("/api/v1/companies/access/accounts/{$account}/keys/{$key}")->assertNoContent();
    app('auth')->forgetGuards();
    $this->withToken($secret)->getJson('/api/v1/data/companies/1')->assertUnauthorized();
});

it('holds an account to its plan, per minute, and counts what it was answered', function (): void {
    $manager = manager();
    $plan = text($this->actingAs($manager)->postJson('/api/v1/companies/access/plans', [
        'name' => 'Trial', 'monthlyPriceBani' => null, 'requestsPerMinute' => 2, 'requestsPerDay' => 1000, 'keysPerAccount' => null,
    ])->assertCreated()->json('plan.id'));
    ['account' => $account, 'secret' => $secret] = keyed($this, $manager, $plan);

    $this->withToken($secret)->getJson('/api/v1/data/companies/1')->assertNotFound();
    $this->withToken($secret)->getJson('/api/v1/data/companies/2')->assertNotFound();
    $this->withToken($secret)->getJson('/api/v1/data/companies/3')->assertTooManyRequests()->assertHeader('Retry-After');

    expect(DB::table('companies_api_usage')->where('account_id', $account)->value('requests'))->toEqual(2);

    $this->actingAs($manager)->getJson('/api/v1/companies/access')
        ->assertJsonPath('accounts.0.requestsToday', 2)->assertJsonPath('accounts.0.keys', 1);
});

it('keeps one default plan, and refuses to delete it or a plan an account is on', function (): void {
    $manager = manager();
    $registered = Plan::query()->sole();
    $partner = text($this->actingAs($manager)->postJson('/api/v1/companies/access/plans', [
        'name' => 'Partner', 'monthlyPriceBani' => 9900, 'requestsPerMinute' => null, 'requestsPerDay' => null, 'keysPerAccount' => null,
    ])->json('plan.id'));

    $this->actingAs($manager)->deleteJson("/api/v1/companies/access/plans/{$registered->id}")->assertUnprocessable();

    $this->actingAs($manager)->postJson("/api/v1/companies/access/plans/{$partner}/default")->assertNoContent();
    expect(Plan::query()->where('is_default', true)->pluck('id')->all())->toBe([$partner]);

    keyed($this, $manager, $registered->id);
    $this->actingAs($manager)->deleteJson("/api/v1/companies/access/plans/{$registered->id}")->assertUnprocessable();
});

it('holds an account to its plan per calendar day, the day the admin counts', function (): void {
    $manager = manager();
    $plan = text($this->actingAs($manager)->postJson('/api/v1/companies/access/plans', [
        'name' => 'Daily', 'monthlyPriceBani' => null, 'requestsPerMinute' => null, 'requestsPerDay' => 2, 'keysPerAccount' => null,
    ])->assertCreated()->json('plan.id'));
    ['secret' => $secret] = keyed($this, $manager, $plan);

    // Late in the day: the day's allowance runs out at midnight, not 24 hours after the first request.
    $this->travelTo(Carbon::today()->setTime(23, 59, 0));
    $this->withToken($secret)->getJson('/api/v1/data/companies/1')->assertNotFound()->assertJsonPath('message', 'No company with CUI 1.');
    $this->withToken($secret)->getJson('/api/v1/data/companies/2')->assertNotFound();
    $retry = $this->withToken($secret)->getJson('/api/v1/data/companies/3')->assertTooManyRequests()->headers->get('Retry-After');
    expect((int) $retry)->toBeLessThanOrEqual(60);

    $this->travelTo(Carbon::tomorrow()->setTime(0, 0, 5));
    $this->withToken($secret)->getJson('/api/v1/data/companies/4')->assertNotFound();
});

it('answers 429 to an address that keeps presenting bad keys, before looking any up', function (): void {
    config()->set('companies.api.failed_keys_per_minute', 3);
    app()->forgetInstance(CompaniesConfig::class);
    ['secret' => $secret] = keyed($this, manager());
    app('auth')->forgetGuards();

    foreach (range(1, 3) as $try) {
        $this->withToken((string) Str::uuid() . '|wrong')->getJson('/api/v1/data/companies/1')->assertUnauthorized();
    }

    $this->withToken((string) Str::uuid() . '|wrong')->getJson('/api/v1/data/companies/1')
        ->assertTooManyRequests()->assertHeader('Retry-After');
    // The same address with a good key is held too, until the minute is over: the count is per address.
    $this->withToken($secret)->getJson('/api/v1/data/companies/1')->assertTooManyRequests();

    $this->travel(61)->seconds();
    $this->withToken($secret)->getJson('/api/v1/data/companies/1')->assertNotFound();
});

it('notes a key\'s last use at most once a minute, without touching anything else', function (): void {
    ['secret' => $secret] = keyed($this, manager());
    app('auth')->forgetGuards();
    $before = DB::table('companies_api_keys')->value('updated_at');

    $this->travelTo(Carbon::parse('2026-12-06 10:00:00'));
    $this->withToken($secret)->getJson('/api/v1/data/companies/1');
    $this->travelTo(Carbon::parse('2026-12-06 10:00:30'));
    $this->withToken($secret)->getJson('/api/v1/data/companies/1');

    $row = DB::table('companies_api_keys')->first();
    expect(Carbon::parse(text($row?->last_used_at))->toDateTimeString())->toBe('2026-12-06 10:00:00')
        ->and($row?->updated_at)->toBe($before);

    $this->travelTo(Carbon::parse('2026-12-06 10:01:00'));
    $this->withToken($secret)->getJson('/api/v1/data/companies/1');
    expect(Carbon::parse(text(DB::table('companies_api_keys')->value('last_used_at')))->toDateTimeString())->toBe('2026-12-06 10:01:00');
});

it('validates what a plan is saved with', function (array $body, string $field): void {
    $this->actingAs(manager())->postJson('/api/v1/companies/access/plans', $body + [
        'name' => 'X', 'monthlyPriceBani' => null, 'requestsPerMinute' => null, 'requestsPerDay' => null, 'keysPerAccount' => null,
    ])->assertUnprocessable()->assertJsonValidationErrors($field);
})->with([
    'a taken name' => [['name' => 'Registered'], 'name'],
    'a zero limit' => [['requestsPerMinute' => 0], 'requestsPerMinute'],
    'a negative price' => [['monthlyPriceBani' => -1], 'monthlyPriceBani'],
    'a limit that is not a number' => [['requestsPerDay' => 'many'], 'requestsPerDay'],
]);

it('deletes an account with its keys and usage', function (): void {
    $manager = manager();
    ['account' => $account, 'secret' => $secret] = keyed($this, $manager);
    $this->withToken($secret)->getJson('/api/v1/data/companies/1');

    $this->actingAs($manager)->deleteJson("/api/v1/companies/access/accounts/{$account}")->assertNoContent();

    expect(Account::query()->count())->toBe(0)
        ->and(DB::table('companies_api_keys')->count())->toBe(0)
        ->and(DB::table('companies_api_usage')->count())->toBe(0);
});

it('writes every change to the audit trail, and keeps those lines from a reader without the module', function (): void {
    $manager = manager();
    ['account' => $account] = keyed($this, $manager);

    $lines = DB::table('audit_events')->where('resource_type', 'like', 'companies.%')->orderBy('occurred_at')->get();
    expect($lines->pluck('event_type')->all())->toBe(['CompaniesAccountCreated', 'CompaniesApiKeyIssued'])
        ->and($lines->pluck('actor_id')->unique()->all())->toBe([$manager->id])
        ->and($lines->first()?->resource_id)->toBe($account);

    $auditor = withRole('ADMIN');
    $seen = $this->actingAs($auditor)->getJson('/api/v1/audit/events?per_page=100')->assertOk()->json('events.*.event_type');
    expect($seen)->not->toContain('CompaniesAccountCreated')->not->toContain('CompaniesApiKeyIssued');
    $this->actingAs($auditor)->getJson('/api/v1/audit/summary')->assertOk()
        ->assertJsonMissing(['CompaniesAccountCreated']);

    $seen = $this->actingAs($manager)->getJson('/api/v1/audit/events?per_page=100')->assertOk()->json('events.*.event_type');
    expect($seen)->toContain('CompaniesAccountCreated')->toContain('CompaniesApiKeyIssued');
});

it('describes the key API from its own routes, to a super administrator only', function (): void {
    $this->actingAs(withRole('ADMIN'))->getJson('/api/v1/companies/access/reference')->assertNotFound();

    $groups = (array) $this->actingAs(manager())->getJson('/api/v1/companies/access/reference')->assertOk()->json('groups');
    $endpoints = collect($groups)->flatMap(static fn (mixed $group): array => is_array($group) && is_array($group['endpoints'] ?? null) ? $group['endpoints'] : []);
    $paths = $endpoints->map(static fn (mixed $endpoint): string => is_array($endpoint) ? text($endpoint['method']) . ' ' . text($endpoint['path']) : '')->all();

    // Every keyed route, and nothing else: no admin route, no session route.
    $keyed = collect(Route::getRoutes()->getRoutes())->filter(KeyApiReference::keyed(...))
        ->map(static fn (\Illuminate\Routing\Route $route): string => implode(' ', array_diff($route->methods(), ['HEAD'])) . ' /' . $route->uri())->sort()->values()->all();

    expect(collect($paths)->sort()->values()->all())->toBe($keyed)
        ->and($paths)->toContain('GET /api/v1/data/companies/{cui}')
        ->and($paths)->not->toContain('GET /api/v1/companies/access');

    $search = $endpoints->first(static fn (mixed $endpoint): bool => is_array($endpoint) && $endpoint['path'] === '/api/v1/data/companies' && $endpoint['method'] === 'GET');
    expect($search)->toBeArray()
        ->and(is_array($search) ? $search['query_parameters'] : null)->toContain('q')
        ->and(is_array($search) ? $search['description'] : '')->toStartWith('A search by name or CUI');
});
