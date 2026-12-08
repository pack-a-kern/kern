<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * The mutable "tip" pointer for each hash chain in `audit_events` (BLUEPRINT.md §4.8's per-chain
 * `sequence`/hash bookkeeping, made explicit as its own table so appends to different chains never
 * contend for the same lock — see `Kern\Audit\Services\AuditChainService`).
 *
 * `chain_key` is either a `tax_subjects.id` UUID (as text, no foreign key) or the literal string
 * `"system"` for events with no subject. `subject_id`'s key into `tax_subjects` is TaxOS's to add
 * (kern/tax-romania's `add_the_keys_into_tax_subjects`), so this package never depends on it. Unlike `audit_events`, this table is legitimately
 * mutated on every append; it carries none of the append-only trigger from the sibling migration.
 */
return new class () extends Migration {
    public function up(): void
    {
        // Asked only with kern/platform installed: see `../merged-migrations.php`.
        if (class_exists(MergedMigrations::class) && MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('audit_chain_heads', static function (Blueprint $table): void {
            $table->string('chain_key')->primary();

            $table->uuid('subject_id')->nullable();
            $table->bigInteger('last_sequence');
            $table->char('last_event_hash', 64);
            $table->timestampTz('created_at', 0)->nullable();
            $table->timestampTz('updated_at', 0)->nullable();

            $table->index('subject_id', 'audit_chain_heads_subject_id_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_chain_heads');
    }
};
