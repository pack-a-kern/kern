<?php

declare(strict_types=1);

namespace App\Companies;

use Kern\Audit\DataTransferObjects\AuditEventInput;
use Kern\Audit\Services\AuditChainService;
use Kern\Companies\Access\Events\ApiAccessChanged;

/**
 * Every change to who may read the company API — a plan, an account, a key — written to this installation's
 * audit chain (ADR 0033 §6). The package raises the event inside the change's transaction and knows nothing of
 * the chain; this runs synchronously in that transaction, so the line and the change commit together.
 *
 * On the system chain (no taxpayer), as the other installation-wide settings are. The payload goes in as a
 * hash, like every audit line; it never holds a key's secret.
 */
final readonly class RecordApiAccessChange
{
    public function __construct(private AuditChainService $audit)
    {
    }

    public function handle(ApiAccessChanged $event): void
    {
        $this->audit->record(AuditEventInput::occurringNow(
            subjectId: null,
            actorId: $event->actorId,
            eventType: 'Companies' . $event->action,
            resourceType: $event->resourceType,
            resourceId: $event->resourceId,
            payloadHash: $this->audit->hashPayload($event->payload),
        ));
    }
}
