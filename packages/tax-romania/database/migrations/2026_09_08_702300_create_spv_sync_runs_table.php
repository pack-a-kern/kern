<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * `spv_sync_runs` (`BLUEPRINT.md` §6.11) — one row per inbox-sync attempt, through either
 * `Kern\TaxRomania\Spv\Contracts\SpvInboxSyncTransport` implementation. `summary_json` carries counts
 * only (`{"message_count": int}` on success, `{"error": "..."}` on failure) — never message
 * titles or any other content (`BLUEPRINT.md` §16).
 *
 * `tax_subject_id` denormalised, same precedent as `spv_sessions`.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('spv_sync_runs', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tax_subject_id');
            $table->uuid('connection_id');
            $table->string('status');
            $table->timestampTz('started_at', 0);
            $table->timestampTz('completed_at', 0)->nullable();
            $table->jsonb('summary_json')->nullable();

            $table->index('connection_id', 'spv_sync_runs_connection_id_index');
            $table->index('tax_subject_id', 'spv_sync_runs_tax_subject_id_index');
            $table->foreign('connection_id', 'spv_sync_runs_connection_id_foreign')->references('id')->on('spv_connections')->cascadeOnDelete();
            $table->foreign('tax_subject_id', 'spv_sync_runs_tax_subject_id_foreign')->references('id')->on('tax_subjects')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('spv_sync_runs');
    }
};
