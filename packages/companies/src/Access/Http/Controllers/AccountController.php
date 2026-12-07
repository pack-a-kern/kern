<?php

declare(strict_types=1);

namespace Kern\Companies\Access\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Kern\Companies\Access\Http\Actor;
use Kern\Companies\Access\Models\Account;
use Kern\Companies\Access\Models\ApiKey;
use Kern\Companies\Access\Models\Plan;
use Kern\Companies\Access\Queries\AccessOverview;
use Kern\Companies\Access\Services\Accounts;

/**
 * API accounts and their keys, as an administrator manages them. Mounted by the installation behind its own manage
 * permission; the actor is the signed-in person, whose id goes into the audit record. A key's secret leaves the
 * server once, in the answer that makes it.
 */
final readonly class AccountController
{
    public function __construct(private Accounts $accounts, private AccessOverview $overview)
    {
    }

    public function index(): JsonResponse
    {
        return new JsonResponse($this->overview->overview());
    }

    public function show(Account $account): JsonResponse
    {
        return new JsonResponse($this->overview->account($account));
    }

    public function store(Request $request): JsonResponse
    {
        [$name, $plan] = $this->nameAndPlan($request);
        $account = $this->accounts->createService($name, $plan, Actor::id($request));

        return new JsonResponse(['id' => $account->id], 201);
    }

    public function update(Request $request, Account $account): Response
    {
        [$name, $plan] = $this->nameAndPlan($request);
        $this->accounts->update($account, $name, $plan, Actor::id($request));

        return new Response(status: 204);
    }

    public function block(Request $request, Account $account): Response
    {
        $this->accounts->setBlocked($account, true, Actor::id($request));

        return new Response(status: 204);
    }

    public function unblock(Request $request, Account $account): Response
    {
        $this->accounts->setBlocked($account, false, Actor::id($request));

        return new Response(status: 204);
    }

    public function destroy(Request $request, Account $account): Response
    {
        $this->accounts->delete($account, Actor::id($request));

        return new Response(status: 204);
    }

    public function issueKey(Request $request, Account $account): JsonResponse
    {
        $valid = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $issued = $this->accounts->issueKey($account, trim((string) $valid['name']), Actor::id($request));

        return new JsonResponse(['id' => $issued['key']->id, 'secret' => $issued['secret']], 201, ['Cache-Control' => 'no-store']);
    }

    public function revokeKey(Request $request, Account $account, string $key): Response
    {
        $found = $account->tokens()->whereKey($key)->first();
        abort_unless($found instanceof ApiKey, 404);
        $this->accounts->revokeKey($found, Actor::id($request));

        return new Response(status: 204);
    }

    /** @return array{0: string, 1: Plan} */
    private function nameAndPlan(Request $request): array
    {
        $valid = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'planId' => ['required', 'uuid', Rule::exists(Plan::class, 'id')],
        ]);

        return [trim((string) $valid['name']), Plan::query()->whereKey((string) $valid['planId'])->firstOrFail()];
    }
}
