<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `ext_company_procurement_stats` — the per-company roll-up of its procurement, so a company profile reads
 * one small row instead of scanning the millions in `ext_company_procurement` (ADR 0032). Keyed by CUI;
 * recomputed for the companies an ingest touched, from the full table, in one grouped query.
 *
 * A plain table rather than a materialised view, so the SQLite lane carries it too and it can be refreshed
 * for just the affected companies.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('ext_company_procurement_stats', function (Blueprint $table): void {
            $table->string('cui', 16)->primary();
            $table->unsignedInteger('contracts_count');
            $table->bigInteger('total_value_bani');
            $table->timestampTz('first_finalized_at')->nullable();
            $table->timestampTz('last_finalized_at')->nullable();
            $table->timestampsTz();

            $table->index('last_finalized_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_company_procurement_stats');
    }
};
