<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * `document_extractions` (`BLUEPRINT.md` §6.6, §14.6) — one row per AI/extraction interpretation
 * attempt for a document: which extractor produced it, its confidence, and its review status.
 * `status` defaults to `PROPOSED` and nothing in this task's code is permitted to write
 * `ACCEPTED` — see `Kern\Documents\Models\DocumentExtraction::accept()`'s docblock, the one
 * place that transition is even possible, which requires a `reviewed_by` human actor.
 *
 * `confidence_decimal` is `decimal(5,4)`, not a float column and never cast to a PHP `float` in
 * the model (`docs/handoff/016-postgres-suite-stabilisation.md` documents exactly this NUMERIC-
 * through-PHP-float trap for the Fx module) — the model casts it to `string`.
 *
 * `reviewed_by` uses `nullOnDelete()`: unlike `audit_events`/`audit_chain_heads`
 * (`docs/handoff/011-identity-tenancy.md` decision #4), this table carries no append-only
 * trigger, so `SET NULL` on a deleted reviewer is an ordinary, safe update.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('document_extractions', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('document_id');
            $table->string('extractor_type');
            $table->string('extractor_version');
            $table->string('model_provider')->nullable();
            $table->string('model_name')->nullable();
            $table->string('schema_version');
            $table->text('result_ciphertext');
            $table->decimal('confidence_decimal', 5, 4)->nullable();
            $table->string('status')->default('PROPOSED');
            $table->uuid('reviewed_by')->nullable();
            $table->timestampTz('created_at', 0)->nullable();
            $table->timestampTz('updated_at', 0)->nullable();
            $table->integer('duration_ms')->nullable();
            $table->integer('prompt_tokens')->nullable();
            $table->integer('completion_tokens')->nullable();

            $table->index('document_id', 'document_extractions_document_id_index');
            $table->index(['document_id', 'status'], 'document_extractions_document_id_status_index');
            $table->foreign('document_id', 'document_extractions_document_id_foreign')->references('id')->on('documents')->cascadeOnDelete();
            $table->foreign('reviewed_by', 'document_extractions_reviewed_by_foreign')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('document_extractions');
    }
};
