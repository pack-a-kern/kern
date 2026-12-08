<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * A law as legislatie.just.ro publishes it: every consolidation, dated, and each provision's history.
 *
 * - `ext_source_documents` gains what the portal's search says about the act — its type as written,
 *   number, date, where it was published and when it entered into force — and the two portal pages
 *   the consolidations are read from.
 * - `ext_source_document_versions.consolidation_ref` is the portal id of the consolidation a version
 *   is, so a consolidation already stored is never downloaded again.
 * - `ext_source_sections` keeps a provision's tables as rows and cells, the date of its latest
 *   amendment note, and a fingerprint of its wording that ignores formatting.
 * - `ext_section_histories` is one row per provision per stretch of time its wording held.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('ext_section_histories', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('source_document_id');
            $table->string('citation_label');
            $table->string('section_type');
            $table->integer('version_index');
            $table->date('valid_from');
            $table->date('valid_until')->nullable();
            $table->char('normative_hash', 64);

            // Deliberately not foreign keys: re-parsing a version replaces its sections, and the
            // history is rebuilt right after — a cascade would only delete rows about to be rewritten.
            $table->uuid('first_section_id');
            $table->uuid('last_section_id');
            $table->integer('snapshot_count');
            $table->date('amended_on')->nullable();
            $table->boolean('coverage_complete');
            $table->timestampTz('created_at', 0)->nullable();
            $table->timestampTz('updated_at', 0)->nullable();
            $table->boolean('dated_by_note')->default(false);

            $table->unique(['source_document_id', 'citation_label', 'version_index'], 'section_histories_version_unique');
            $table->index(['source_document_id', 'citation_label', 'valid_from'], 'section_histories_lookup');
            $table->foreign('source_document_id', 'ext_section_histories_source_document_id_foreign')->references('id')->on('ext_source_documents')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_section_histories');
    }
};
