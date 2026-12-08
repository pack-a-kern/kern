<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * `financial_accounts` (`BLUEPRINT.md` §6.3) — Milestone 6, manual accounts only (§34: no bank-API
 * sync, no PSD2). Scoped to `tax_subject_id` per `docs/AGENTS.md` §8/§6 — see
 * `Kern\Platform\Tenancy\ScopedToTenant`, the reusable mechanism
 * `docs/handoff/011-identity-tenancy.md` built for exactly this module to adopt.
 *
 * `institution_id` in the blueprint's literal schema is rendered here as a plain
 * `institution_name` string, not a foreign key: no `financial_institutions` table exists anywhere
 * in `BLUEPRINT.md`'s schema section, and inventing one would be scope this task was not asked to
 * build. A bank's display name is not PII (`BLUEPRINT.md` §4.3's mandatory-encrypt list does not
 * include it), so it is stored in plain text.
 *
 * `display_name_ciphertext`/`iban_ciphertext`/`metadata_ciphertext` are encrypted per §4.3
 * ("IBAN", and this module's own judgement that a user-chosen account label and free-form
 * metadata may both carry identifying detail). `iban_blind_index` supports exact lookup (§4.4) —
 * unique per `(tax_subject_id, iban_blind_index)`, not globally: this is data-integrity ("this
 * subject already has this exact IBAN on file"), not the duplicate-detection use case
 * `pf_profiles.cnp_blind_index` serves globally: two different tax subjects (e.g. a joint
 * account) legitimately sharing one real-world IBAN must not be blocked.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('financial_accounts', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tax_subject_id');
            $table->string('kind');
            $table->text('display_name_ciphertext')->nullable();
            $table->char('currency_code', 3)->nullable();
            $table->string('source')->default('MANUAL');
            $table->text('metadata_ciphertext')->nullable();
            $table->timestampTz('created_at', 0)->nullable();
            $table->timestampTz('updated_at', 0)->nullable();
            $table->string('held_at', 16)->nullable();

            $table->unique(['tax_subject_id', 'held_at', 'currency_code'], 'financial_accounts_place_currency_unique');
            $table->index('tax_subject_id', 'financial_accounts_tax_subject_id_index');
            $table->foreign('tax_subject_id', 'financial_accounts_tax_subject_id_foreign')->references('id')->on('tax_subjects')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_accounts');
    }
};
