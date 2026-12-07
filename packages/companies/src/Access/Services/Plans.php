<?php

declare(strict_types=1);

namespace Kern\Companies\Access\Services;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Validation\ValidationException;
use Kern\Companies\Access\Events\ApiAccessChanged;
use Kern\Companies\Access\Models\Account;
use Kern\Companies\Access\Models\Plan;

/**
 * The plans an account can be on, as an administrator edits them (ADR 0033 §6). Each change is one transaction
 * with its {@see ApiAccessChanged}, so the audit record and the change land together or not at all.
 */
final readonly class Plans
{
    public const string RESOURCE = 'companies.plan';

    public function __construct(private ConnectionInterface $db, private Dispatcher $events)
    {
    }

    public function create(PlanLimits $limits, string $actorId): Plan
    {
        return $this->db->transaction(function () use ($limits, $actorId): Plan {
            $plan = Plan::query()->create([...$limits->attributes(), 'is_default' => false]);
            $this->changed('PlanCreated', $plan, $actorId, $limits->attributes());

            return $plan;
        });
    }

    public function update(Plan $plan, PlanLimits $limits, string $actorId): Plan
    {
        return $this->db->transaction(function () use ($plan, $limits, $actorId): Plan {
            $before = $plan->only(array_keys($limits->attributes()));
            $plan->update($limits->attributes());
            $this->changed('PlanUpdated', $plan, $actorId, ['before' => $before, 'after' => $limits->attributes()]);

            return $plan;
        });
    }

    /** The plan a new account starts on. The old default stays as it is, only no longer the default. */
    public function makeDefault(Plan $plan, string $actorId): void
    {
        $this->db->transaction(function () use ($plan, $actorId): void {
            // Off first: the partial unique index allows one `true` at a time, even within the transaction.
            Plan::query()->whereKeyNot($plan->id)->where('is_default', true)->update(['is_default' => false]);
            $plan->update(['is_default' => true]);
            $this->changed('PlanMadeDefault', $plan, $actorId, ['name' => $plan->name]);
        });
    }

    /** Refused for the default plan and for a plan an account is on: move those accounts first. */
    /**
     * The checks run on the plan's row locked for the change: an account being put on the plan at the same moment
     * waits for this to commit (its foreign key reads the same row), so either it sees the plan gone or the
     * check here sees it — never a delete that the database refuses with a 500.
     */
    public function delete(Plan $plan, string $actorId): void
    {
        $this->db->transaction(function () use ($plan, $actorId): void {
            $plan = Plan::query()->whereKey($plan->id)->lockForUpdate()->firstOrFail();

            if ($plan->is_default) {
                throw ValidationException::withMessages(['plan' => 'The default plan cannot be deleted. Make another plan the default first.']);
            }

            if (Account::query()->where('plan_id', $plan->id)->exists()) {
                throw ValidationException::withMessages(['plan' => 'Accounts are on this plan. Move them to another plan first.']);
            }

            $plan->delete();
            $this->changed('PlanDeleted', $plan, $actorId, ['name' => $plan->name]);
        });
    }

    /** @param array<string, mixed> $payload */
    private function changed(string $action, Plan $plan, string $actorId, array $payload): void
    {
        $this->events->dispatch(new ApiAccessChanged($action, self::RESOURCE, $plan->id, $actorId, $payload));
    }
}
