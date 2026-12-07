<?php

declare(strict_types=1);

namespace Kern\Companies\Access\Events;

/**
 * Something about who may read the API changed: a plan, an account, a key (ADR 0033 §6). Dispatched inside the
 * change's own transaction, so a listener that writes the installation's audit record commits or rolls back with
 * it. The payload names what changed — never a key's secret, not even its hash.
 */
final readonly class ApiAccessChanged
{
    /**
     * @param  string  $action  e.g. `PlanCreated`, `ApiKeyRevoked`
     * @param  string  $resourceType  `companies.plan`, `companies.account` or `companies.api_key`: the module's
     *                               prefix, by which an installation can keep these lines from a reader who may
     *                               not see the module
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $action,
        public string $resourceType,
        public string $resourceId,
        public string $actorId,
        public array $payload,
    ) {
    }
}
