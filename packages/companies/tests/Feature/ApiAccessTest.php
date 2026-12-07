<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Kern\Companies\Access\Events\ApiAccessChanged;
use Kern\Companies\Access\Models\Account;
use Kern\Companies\Access\Models\ApiKey;
use Kern\Companies\Access\Models\Plan;
use Kern\Companies\Access\Services\Accounts;
use Kern\Companies\Access\Services\PlanLimits;
use Kern\Companies\Access\Services\Plans;

/*
 * API access on its own, with no platform: the services raise an event for every change (the installation audits
 * it), keys are Sanctum's in the module's table, and the key middleware answers with no session.
 */

const ACTOR = '0193a000-0000-7000-8000-000000000001';

function defaultPlan(): Plan
{
    return Plan::query()->where('is_default', true)->sole();
}

it('raises one event per change, naming the actor and never the secret', function (): void {
    Event::fake([ApiAccessChanged::class]);
    $accounts = app(Accounts::class);

    $account = $accounts->createService('Site', defaultPlan(), ACTOR);
    $issued = $accounts->issueKey($account, 'prod', ACTOR);
    $accounts->setBlocked($account, true, ACTOR);
    $accounts->setBlocked($account, true, ACTOR);   // already blocked: nothing changes, nothing is raised
    $accounts->revokeKey($issued['key'], ACTOR);
    $accounts->delete($account, ACTOR);

    $raised = [];
    Event::assertDispatched(ApiAccessChanged::class, function (ApiAccessChanged $event) use (&$raised, $issued): bool {
        $raised[] = $event->action;
        expect($event->actorId)->toBe(ACTOR)
            ->and(json_encode($event->payload))->not->toContain(explode('|', $issued['secret'], 2)[1]);

        return true;
    });
    expect($raised)->toBe(['AccountCreated', 'ApiKeyIssued', 'AccountBlocked', 'ApiKeyRevoked', 'AccountDeleted']);
});

it('stores only the hash of a key, and finds it only by its id and secret', function (): void {
    $account = app(Accounts::class)->createService('Site', defaultPlan(), ACTOR);
    ['key' => $key, 'secret' => $secret] = app(Accounts::class)->issueKey($account, 'prod', ACTOR);
    [$id, $plain] = explode('|', $secret, 2);

    expect($id)->toBe($key->id)
        ->and(DB::table('companies_api_keys')->value('token'))->toBe(hash('sha256', $plain))
        ->and(DB::table('companies_api_keys')->value('tokenable_type'))->toBe('companies_account')
        ->and(ApiKey::findToken($secret)?->id)->toBe($key->id)
        ->and(ApiKey::findToken($plain))->toBeNull()                       // a bare secret is not searched for
        ->and(ApiKey::findToken("{$id}|wrong"))->toBeNull()
        ->and(ApiKey::findToken('not-a-uuid|' . $plain))->toBeNull();
});

it('holds at most one default plan in the schema itself', function (): void {
    Plan::query()->create(['name' => 'Second', 'is_default' => true]);
})->throws(QueryException::class);

it('moves the default, and refuses to delete the default plan or one in use', function (): void {
    $plans = app(Plans::class);
    $partner = $plans->create(new PlanLimits('Partner', 9900, 60, null, null), ACTOR);

    $plans->makeDefault($partner, ACTOR);
    expect(defaultPlan()->id)->toBe($partner->id);

    app(Accounts::class)->createService('Site', $partner, ACTOR);
    expect(fn () => $plans->delete($partner, ACTOR))->toThrow(ValidationException::class);

    $registered = Plan::query()->where('name', 'Registered')->sole();
    $plans->delete($registered, ACTOR);
    expect(Plan::query()->pluck('name')->all())->toBe(['Partner']);
});

it('answers a key holder without a session, held to the plan and counted', function (): void {
    $plan = app(Plans::class)->create(new PlanLimits('Trial', null, null, 2, null), ACTOR);
    $account = app(Accounts::class)->createService('Site', $plan, ACTOR);
    $secret = app(Accounts::class)->issueKey($account, 'prod', ACTOR)['secret'];

    $this->getJson('/api/keyed/companies/1')->assertUnauthorized();
    $this->withToken($secret)->getJson('/api/keyed/companies/1')->assertNotFound();
    $this->withToken($secret)->getJson('/api/keyed/companies/2')->assertNotFound();
    $this->withToken($secret)->getJson('/api/keyed/companies/3')->assertTooManyRequests();

    expect((int) DB::table('companies_api_usage')->value('requests'))->toBe(2)
        ->and(ApiKey::query()->sole()->last_used_at)->not->toBeNull();

    app(Accounts::class)->setBlocked(Account::query()->sole(), true, ACTOR);
    $this->withToken($secret)->getJson('/api/keyed/companies/4')->assertUnauthorized();
});

it('holds an account to its plan\'s number of keys, and lets it make one again once one is revoked', function (): void {
    $plan = app(Plans::class)->create(new PlanLimits('Two keys', null, null, null, 2), ACTOR);
    $accounts = app(Accounts::class);
    $account = $accounts->createService('Site', $plan, ACTOR);

    $first = $accounts->issueKey($account, 'one', ACTOR);
    $accounts->issueKey($account, 'two', ACTOR);

    expect(fn () => $accounts->issueKey($account, 'three', ACTOR))->toThrow(ValidationException::class);

    $accounts->revokeKey($first['key'], ACTOR);
    $accounts->issueKey($account, 'three', ACTOR);

    expect(ApiKey::query()->pluck('name')->sort()->values()->all())->toBe(['three', 'two']);
});

it('keeps no limit on keys for a plan that sets none', function (): void {
    $accounts = app(Accounts::class);
    $account = $accounts->createService('Site', defaultPlan(), ACTOR);

    foreach (range(1, 5) as $n) {
        $accounts->issueKey($account, "key {$n}", ACTOR);
    }

    expect(ApiKey::query()->count())->toBe(5)->and(defaultPlan()->keys_per_account)->toBeNull();
});

it('gives an account its usage day by day over the window, a quiet day as 0, today last', function (): void {
    $this->travelTo(Illuminate\Support\Carbon::parse('2026-12-06 12:00:00'));
    $account = app(Accounts::class)->createService('Site', defaultPlan(), ACTOR);
    $other = app(Accounts::class)->createService('Other', defaultPlan(), ACTOR);
    DB::table('companies_api_usage')->insert([
        ['account_id' => $account->id, 'day' => '2026-12-06', 'requests' => 7],
        ['account_id' => $account->id, 'day' => '2026-12-01', 'requests' => 3],
        ['account_id' => $account->id, 'day' => '2026-10-01', 'requests' => 99],
        ['account_id' => $other->id, 'day' => '2026-12-06', 'requests' => 50],
    ]);

    $detail = app(Kern\Companies\Access\Queries\AccessOverview::class)->account($account);
    $days = $detail['usageByDay'];

    expect($days)->toHaveCount(Kern\Companies\Access\Queries\AccessOverview::USAGE_DAYS)
        ->and($days[0]['day'])->toBe('2026-11-07')
        ->and(end($days))->toBe(['day' => '2026-12-06', 'requests' => 7])
        ->and(collect($days)->firstWhere('day', '2026-12-01'))->toBe(['day' => '2026-12-01', 'requests' => 3])
        ->and(collect($days)->firstWhere('day', '2026-12-02'))->toBe(['day' => '2026-12-02', 'requests' => 0])
        ->and($detail['requestsToday'])->toBe(7)
        ->and($detail['requestsWindow'])->toBe(10);
});
