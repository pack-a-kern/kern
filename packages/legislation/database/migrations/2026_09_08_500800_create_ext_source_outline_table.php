<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * A law's table of contents, and embeddings that outlive a re-parse.
 *
 * - `ext_source_outline` is one row per heading of a version — Titlul IV, Capitolul IV, Secțiunea
 *   1 — with its name, and `ext_source_sections.outline_id` says which heading an article or annex
 *   stands under. It is what leads from a kind of taxpayer to its part of the law: Title IV is the
 *   income tax of natural persons, its chapters the categories of income.
 * - `ext_chunk_embeddings` keeps each text's vector by the text's hash and the model. Re-parsing a
 *   version recreates its chunks, which used to throw away every vector and send the whole law back
 *   to the model; now a chunk whose text was ever embedded takes its vector from here.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('ext_source_outline', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('document_version_id');
            $table->uuid('parent_id')->nullable();
            $table->string('level');

            // "Titlul IV", and its name — "Impozitul pe venit".
            $table->string('label');
            $table->text('name');

            // The labels from the top — "Titlul IV Capitolul IV" — the same in every consolidation, so
            // a chapter can be followed from one to the next.
            $table->string('path');

            // Among its siblings, and in the whole table of contents: reading order.
            $table->integer('ordinal');
            $table->integer('position');
            $table->timestampTz('created_at', 0)->nullable();
            $table->timestampTz('updated_at', 0)->nullable();

            $table->index(['document_version_id', 'path'], 'source_outline_path');
            $table->foreign('document_version_id', 'ext_source_outline_document_version_id_foreign')->references('id')->on('ext_source_document_versions')->cascadeOnDelete();
        });

        // Its keys into itself, once its primary key exists.
        Schema::table('ext_source_outline', static function (Blueprint $table): void {
            $table->foreign('parent_id', 'ext_source_outline_parent_id_foreign')->references('id')->on('ext_source_outline')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_source_outline');
    }
};
