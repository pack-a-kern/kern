<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `ext_company_procurement_stats` — the per-company roll-up of what a company won in public procurement —
 * its contracts, each counted once, and its direct acquisitions — so a company profile reads one small row
 * instead of the millions of SEAP facts (ADR 0032). Keyed by CUI, read by it; rebuilt whole after an import, in
 * one grouped statement.
 *
 * A plain table rather than a materialised view, so the SQLite lane carries it too.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('ext_company_procurement_stats', static function (Blueprint $table): void {
            $table->string('cui', 16)->primary();
            $table->unsignedInteger('contracts_count');
            $table->bigInteger('total_value_bani');
            $table->timestampTz('first_finalized_at')->nullable();
            $table->timestampTz('last_finalized_at')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_company_procurement_stats');
    }
};
