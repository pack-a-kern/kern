<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * `source_document_versions` (`BLUEPRINT.md` §6.8/§9.1) — one immutable row per distinct byte
 * sequence ever fetched for a `source_document`. **Never updated, never deleted** by application
 * code (`docs/AGENTS.md` rule 17, "overwrite a raw official source" — forbidden).
 *
 * `content_sha256` is the identity of the content, not just an integrity check: it names the
 * object's path in `Kern\Legislation\Storage\RawSourceObjectStore` (content-addressed
 * storage), and the unique index below on `(source_document_id, content_sha256)` is what makes
 * re-ingesting byte-identical content a no-op rather than a duplicate row — BLUEPRINT.md §7.2's
 * "idempotent" requirement and this milestone's own "importing the same document twice changes
 * nothing" test.
 *
 * `parser_version`/`supersedes_version_id`/`status` from `BLUEPRINT.md` §6.8's fuller schema are
 * deliberately not included here: those describe the legislation *parsing* pipeline (Milestone 3
 * — structural parsing, chunking, candidate extraction), which does not exist yet. Adding them
 * now, unused, would be exactly the "speculative scaffolding" `docs/CODE-QUALITY.md` §2 forbids.
 * Whoever builds Milestone 3 adds them in a new migration when the parsing pipeline actually
 * needs them.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('ext_source_document_versions', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('source_document_id');
            $table->timestampTz('retrieved_at', 0);
            $table->date('effective_from')->nullable();
            $table->date('effective_until')->nullable();
            $table->char('content_sha256', 64);
            $table->string('raw_object_path');
            $table->bigInteger('size_bytes');
            $table->string('content_type')->nullable();
            $table->timestampTz('created_at', 0)->nullable();
            $table->timestampTz('updated_at', 0)->nullable();
            $table->string('parser_version')->nullable();
            $table->uuid('supersedes_version_id')->nullable();
            $table->string('status')->default('PENDING');
            $table->string('consolidation_ref')->nullable();

            $table->unique(['source_document_id', 'content_sha256'], 'ext_source_document_versions_content_unique');
            $table->unique(['source_document_id', 'consolidation_ref'], 'source_document_versions_consolidation_unique');
            $table->foreign('source_document_id', 'ext_source_document_versions_source_document_id_foreign')->references('id')->on('ext_source_documents');
        });

        // Its keys into itself, once its primary key exists.
        Schema::table('ext_source_document_versions', static function (Blueprint $table): void {
            $table->foreign('supersedes_version_id', 'ext_source_document_versions_supersedes_version_id_foreign')->references('id')->on('ext_source_document_versions');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_source_document_versions');
    }
};
