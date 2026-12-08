<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * `security_events` (`BLUEPRINT.md` §6.1) — a lightweight, queryable log of security-relevant
 * occurrences (denied cross-tenant access, revoked-membership access attempts, and — once a later
 * task builds authentication — failed logins, session revocations, etc.).
 *
 * This is deliberately **not** the tamper-evident hash chain `Kern\Audit` owns
 * (`audit_events`/`audit_chain_heads`, docs/handoff/006-audit-chain.md): `security_events` is an
 * operational/monitoring log meant to be queried and alerted on directly (`BLUEPRINT.md` §23's "SPV
 * login failure by reason" class of metric), not a forensic ledger. A denied cross-tenant access
 * attempt is written here by `Kern\Platform\Tenancy\TenantContext`; nothing in this task
 * also chains it through `AuditChainService` — recording the same event twice in two systems with
 * different retention/verification semantics was judged unnecessary duplication for this task's
 * scope (see docs/handoff/011-identity-tenancy.md).
 *
 * `context_json` carries structural identifiers only (resource type/id, reason codes) — never PII,
 * per `BLUEPRINT.md` §23. No foreign keys on `user_id`/`subject_id`: a security event must remain
 * even if the referenced row is later deleted (e.g. a since-deleted `TaxSubject`), so both are
 * nullable, unindexed-by-FK, `set null` is not applicable since there is no FK to cascade.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('security_events', static function (Blueprint $table): void {
            $table->char('id', 26)->primary();
            $table->string('event_type');
            $table->uuid('user_id')->nullable();
            $table->uuid('subject_id')->nullable();
            $table->jsonb('context_json')->default('{}');
            $table->timestampTz('occurred_at', 0);
            $table->timestampTz('created_at', 0);

            $table->index('subject_id', 'security_events_subject_id_index');
            $table->index('user_id', 'security_events_user_id_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('security_events');
    }
};
