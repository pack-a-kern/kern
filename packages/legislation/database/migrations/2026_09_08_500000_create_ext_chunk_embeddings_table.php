<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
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

        // Postgres alone: the vector type is pgvector's, and the retrieval it serves runs nowhere else.
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement(<<<'SQL'
            CREATE TABLE ext_chunk_embeddings (
                text_hash character(64) PRIMARY KEY,
                embedding_model varchar(255) NOT NULL,
                embedding_dim integer NOT NULL,
                embedding vector(384) NOT NULL,
                created_at timestamp with time zone NOT NULL DEFAULT now()
            )
            SQL);
        DB::statement('CREATE INDEX ext_chunk_embeddings_embedding_hnsw ON ext_chunk_embeddings USING hnsw (embedding vector_cosine_ops)');
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_chunk_embeddings');
    }
};
