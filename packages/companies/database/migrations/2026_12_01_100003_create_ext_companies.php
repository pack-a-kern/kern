<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `ext_companies` — one row per Romanian company, its public identity and standing (ADR 0032). Keyed by
 * CUI, the same for everyone, owned by no tenant; a taxpayer that is a company links to this row from the
 * tenant side, it does not own it.
 *
 * The place is held two ways: the SIRUTA codes for county and locality, for grouping, filtering and a map
 * pin, and the names exactly as the source gave them, because a source's locality may not resolve to a
 * code. The codes are indexed but not foreign-key-constrained to `ext_siruta`: the territorial set is
 * loaded on its own schedule and a company may arrive naming a place not yet (or no longer) in it, which
 * must not fail the write. The same holds for `caen_code`, kept beside the revision it speaks.
 *
 * `status` is the reduced `CompanyStatus`; `status_label` keeps the source's own words. `source` names
 * who last wrote the row and `raw_object_key` points at the response it was read from, kept as evidence in
 * the object store. `last_seen_at` is when the latest snapshot still carried this company — the signal the
 * watcher diffs to notice a closure.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('ext_companies', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            // Normalised to digits only; the one identifier every source agrees on.
            $table->string('cui', 16)->unique();
            $table->string('reg_com', 24)->nullable();
            $table->string('name', 255);
            $table->string('legal_form', 32)->nullable();

            $table->string('status', 16);
            $table->string('status_label', 120)->nullable();
            $table->timestampTz('status_as_of')->nullable();

            $table->string('caen_code', 8)->nullable();
            $table->string('caen_revision', 8)->nullable();

            $table->unsignedInteger('county_siruta_code')->nullable();
            $table->unsignedInteger('locality_siruta_code')->nullable();
            $table->string('county_name', 64)->nullable();
            $table->string('locality_name', 120)->nullable();
            $table->string('address', 255)->nullable();
            $table->string('postal_code', 12)->nullable();

            $table->date('registered_at')->nullable();
            $table->date('dissolved_at')->nullable();

            $table->string('source', 32);
            $table->string('raw_object_key', 255)->nullable();
            $table->timestampTz('first_seen_at')->nullable();
            $table->timestampTz('last_seen_at')->nullable();
            $table->timestampsTz();

            $table->index('reg_com');
            $table->index('status');
            $table->index(['caen_revision', 'caen_code']);
            $table->index('county_siruta_code');
            $table->index('locality_siruta_code');
            // One page of companies by name, the id breaking a tie — read off the index, not sorted whole.
            $table->index(['status', 'name', 'id'], 'companies_by_name');
        });

        // Fuzzy search by name, accents and case aside — Postgres only, as the rest of the record's are.
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::unprepared('CREATE INDEX ext_companies_name_trgm ON ext_companies USING gin (kern_unaccent(lower(name)) gin_trgm_ops)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_companies');
    }
};
