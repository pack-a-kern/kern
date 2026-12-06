<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `ext_payers` — every legal person the Ministry of Finance registers as a taxpayer, as its yearly
 * "Date de identificare plătitori" lists it (ADR 0032): companies, and the public institutions — town halls,
 * schools, hospitals — that no trade register holds. One row per CUI: its name, the unit it is (head office,
 * branch), where it is, and its standing in the register.
 *
 * Its place points at its spelling in `ext_place_names` — a Bucharest sector folded into the locality, as ONRC
 * writes it. The register's natural persons are never stored. Each row names the import run that last read it,
 * whose row names the file and its evidence; an edition's rows no run of it wrote are removed after it.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('ext_payers', static function (Blueprint $table): void {
            $table->string('cui', 16)->primary();
            $table->string('parent_cui', 16)->nullable();
            $table->string('name', 255);
            $table->string('unit_kind', 32)->nullable();
            $table->string('status_label', 64)->nullable();
            $table->foreignId('place_name_id')->nullable()->index()->constrained('ext_place_names');
            $table->string('address', 255)->nullable();
            $table->string('postal_code', 12)->nullable();
            // The rows an edition did not list are found by their run.
            $table->foreignUuid('source_run_id')->index()->constrained('ext_company_source_runs');
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_payers');
    }
};
