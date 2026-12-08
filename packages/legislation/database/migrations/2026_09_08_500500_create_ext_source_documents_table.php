<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * `source_documents` (`BLUEPRINT.md` §6.8) — one row per logical document a source publishes (e.g.
 * "BNR daily FX rates feed", "BNR yearly FX archive for 2025", a specific ANAF instruction PDF).
 * Content changes over time are versions (`source_document_versions`), never a new row here.
 *
 * `document_type` is a free-form code owned by whichever module ingests it (`FX_DAILY`/
 * `FX_YEARLY` for this milestone's BNR importer; `Kern\Legislation` intentionally does not
 * constrain it to an enum — Milestone 3's legislation ingestion will add its own values, and a
 * DB-level enum would force every future document type through this migration's file).
 *
 * `external_identifier` disambiguates multiple documents from the same source and type that would
 * otherwise collide on `canonical_url` alone changing over time (e.g. the yearly archive's
 * identifier is the year itself, `"2025"`, `"2026"`, ... — the URL for a given year may even
 * change if BNR restructures its site, but the identifier does not).
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('ext_source_documents', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('official_source_id');
            $table->string('document_type');
            $table->string('external_identifier')->nullable();
            $table->text('canonical_url');
            $table->text('title')->nullable();
            $table->string('issuer')->nullable();
            $table->date('publication_date')->nullable();
            $table->timestampTz('created_at', 0)->nullable();
            $table->timestampTz('updated_at', 0)->nullable();
            $table->string('act_type_label')->nullable();
            $table->string('act_number')->nullable();
            $table->date('act_date')->nullable();
            $table->string('official_journal')->nullable();
            $table->string('official_journal_number')->nullable();
            $table->date('in_force_from')->nullable();
            $table->string('portal_document_id')->nullable();
            $table->string('consolidated_document_id')->nullable();

            // Every consolidation the portal lists — date, portal id, address, and whether reading
            // it failed — so a sync can be resumed, and a gap in the history can be named.
            $table->jsonb('consolidations')->nullable();
            $table->timestampTz('last_synced_at', 0)->nullable();
            $table->string('reading_stopped', 32)->nullable();
            $table->timestampTz('reading_stopped_at', 0)->nullable();
            $table->uuid('found_by_watch_id')->nullable();

            $table->unique(['official_source_id', 'document_type', 'external_identifier'], 'ext_source_documents_identity_unique');
            $table->index('found_by_watch_id', 'ext_source_documents_found_by_watch_id_index');
            $table->index(['official_source_id', 'act_date', 'id'], 'source_documents_by_act_date');
            $table->foreign('found_by_watch_id', 'ext_source_documents_found_by_watch_id_foreign')->references('id')->on('ext_law_watches')->nullOnDelete();
            $table->foreign('official_source_id', 'ext_source_documents_official_source_id_foreign')->references('id')->on('ext_official_sources');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_source_documents');
    }
};
