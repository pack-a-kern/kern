<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `ext_company_procurement` — one row per public-procurement record a company took part in: a direct
 * acquisition or a tender, from SEAP/e-licitatie (ADR 0032). Public data, owned by none.
 *
 * Keyed to a company by `supplier_cui` (the winner) and to a public buyer by `authority_cui`, both the
 * leading fiscal code the source writes before a party's name — kept beside the names, and indexed, but
 * not foreign-key-constrained, since the procurement set is read on its own and a party's company row may
 * not exist yet. Money is bani; the source's own value and the ceiling are both kept. `(kind, external_id)`
 * is unique, so re-reading a day updates rather than duplicates.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('ext_company_procurement', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('kind', 24);
            $table->string('external_id', 32);
            $table->string('public_code', 32)->nullable();
            $table->string('object_name', 500);
            $table->string('cpv_code', 16)->nullable();
            $table->string('cpv_label', 255)->nullable();
            $table->string('supplier_cui', 16)->nullable();
            $table->string('supplier_name', 255)->nullable();
            $table->string('authority_cui', 16)->nullable();
            $table->string('authority_name', 255)->nullable();
            $table->string('state_label', 80)->nullable();
            $table->bigInteger('estimated_value_bani')->nullable();
            $table->bigInteger('closing_value_bani')->nullable();
            $table->timestampTz('published_at')->nullable();
            $table->timestampTz('finalized_at')->nullable();
            $table->string('source', 16);
            $table->string('raw_object_key', 255)->nullable();
            $table->timestampsTz();

            $table->unique(['kind', 'external_id']);
            // The company profile reads its contracts newest-first off this index.
            $table->index(['supplier_cui', 'finalized_at']);
            $table->index(['authority_cui', 'finalized_at']);
            $table->index('cpv_code');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_company_procurement');
    }
};
