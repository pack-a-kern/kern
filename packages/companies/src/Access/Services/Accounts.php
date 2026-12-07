<?php

declare(strict_types=1);

namespace Kern\Companies\Access\Services;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Kern\Companies\Access\Enums\AccountKind;
use Kern\Companies\Access\Events\ApiAccessChanged;
use Kern\Companies\Access\Models\Account;
use Kern\Companies\Access\Models\ApiKey;
use Kern\Companies\Access\Models\Plan;

/**
 * API accounts and their keys, as an administrator manages them (ADR 0033 §6): a service account made, put on a
 * plan, blocked, deleted; a key made — its secret returned once and never stored — or revoked. Each change is one
 * transaction with its {@see ApiAccessChanged}, so the audit record and the change land together or not at all.
 */
final readonly class Accounts
{
    public const string ACCOUNT = 'companies.account';

    public const string KEY = 'companies.api_key';

    public function __construct(private ConnectionInterface $db, private Dispatcher $events)
    {
    }

    public function createService(string $name, Plan $plan, string $actorId): Account
    {
        return $this->db->transaction(function () use ($name, $plan, $actorId): Account {
            $account = Account::query()->create(['kind' => AccountKind::Service, 'name' => $name, 'plan_id' => $plan->id]);
            $this->changed('AccountCreated', self::ACCOUNT, $account->id, $actorId, ['name' => $name, 'kind' => AccountKind::Service->value, 'plan' => $plan->name]);

            return $account;
        });
    }

    public function update(Account $account, string $name, Plan $plan, string $actorId): void
    {
        $this->db->transaction(function () use ($account, $name, $plan, $actorId): void {
            $before = ['name' => $account->name, 'plan_id' => $account->plan_id];
            $account->update(['name' => $name, 'plan_id' => $plan->id]);
            $this->changed('AccountUpdated', self::ACCOUNT, $account->id, $actorId, ['before' => $before, 'after' => ['name' => $name, 'plan_id' => $plan->id]]);
        });
    }

    /** Blocked, every key of the account is refused; unblocked, they work again. */
    public function setBlocked(Account $account, bool $blocked, string $actorId): void
    {
        if ($account->isBlocked() === $blocked) {
            return;
        }

        $this->db->transaction(function () use ($account, $blocked, $actorId): void {
            $account->update(['blocked_at' => $blocked ? Carbon::now() : null]);
            $this->changed($blocked ? 'AccountBlocked' : 'AccountUnblocked', self::ACCOUNT, $account->id, $actorId, ['name' => $account->name]);
        });
    }

    /** The account, its keys and its usage. A key has a polymorphic owner and so no foreign key: deleted here. */
    public function delete(Account $account, string $actorId): void
    {
        $this->db->transaction(function () use ($account, $actorId): void {
            $keys = $account->tokens()->delete();
            $account->delete();
            $this->changed('AccountDeleted', self::ACCOUNT, $account->id, $actorId, ['name' => $account->name, 'keys_deleted' => $keys]);
        });
    }

    /** @return array{key: ApiKey, secret: string} the whole key, `<id>|<secret>`, to show once */
    public function issueKey(Account $account, string $name, string $actorId): array
    {
        return $this->db->transaction(function () use ($account, $name, $actorId): array {
            // The account's row locked first: two keys asked for at once are counted one after the other, so a plan's
            // limit cannot be passed by asking twice in the same moment.
            $account = Account::query()->with('plan')->whereKey($account->id)->lockForUpdate()->firstOrFail();
            $limit = $account->plan->keys_per_account;

            if ($limit !== null && $account->tokens()->count() >= $limit) {
                throw ValidationException::withMessages([
                    'name' => "The account's plan allows {$limit} key(s), and it holds as many. Revoke one, or move the account to another plan.",
                ]);
            }

            $issued = $account->createToken($name);
            /** @var ApiKey $key */
            $key = $issued->accessToken;
            $this->changed('ApiKeyIssued', self::KEY, $key->id, $actorId, ['account_id' => $account->id, 'name' => $name]);

            return ['key' => $key, 'secret' => $issued->plainTextToken];
        });
    }

    public function revokeKey(ApiKey $key, string $actorId): void
    {
        $this->db->transaction(function () use ($key, $actorId): void {
            $key->delete();
            $this->changed('ApiKeyRevoked', self::KEY, $key->id, $actorId, ['account_id' => $key->tokenable_id, 'name' => $key->name]);
        });
    }

    /** @param array<string, mixed> $payload */
    private function changed(string $action, string $resource, string $id, string $actorId, array $payload): void
    {
        $this->events->dispatch(new ApiAccessChanged($action, $resource, $id, $actorId, $payload));
    }
}
