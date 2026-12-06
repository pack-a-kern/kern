<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `ext_companies` — one row per Romanian company, its public identity (ADR 0032). Keyed by CUI, the one
 * identifier every source agrees on; the same for everyone, owned by no tenant — a taxpayer that is a company
 * links to this row from the tenant side, it does not own it. It carries only what its sources give, so loading
 * the register is a plain copy:
 *
 * - **No stored standing.** A company's standing is read from its ONRC states when it is shown
 *   ({@see \Kern\Companies\Sources\Onrc\CompanyStanding}); for a company only ANAF knows, ANAF's word is kept
 *   with ANAF's other facts, in `ext_company_tax_status.registration_status`.
 * - **Its place is a pointer** at its spelling in `ext_place_names`, which holds the SIRUTA codes — never the
 *   names repeated on four million rows.
 * - **The CAEN code is not constrained:** the nomenclature loads on its own schedule, and a company naming a
 *   code not (yet) in it must not fail the write; it is kept beside the revision it speaks.
 *
 * `source` names who last wrote the row and `raw_object_key` the published file it was read from, kept as
 * evidence. `missing_since` marks a company the latest ONRC file no longer lists, from when; it is cleared if
 * the company returns — so an import writes only what changed, never a date on every row.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('ext_companies', static function (Blueprint $table): void {
            // Normalised to digits only.
            $table->string('cui', 16)->primary();
            // Its states and authorised activities are keyed by it.
            $table->string('reg_com', 24)->nullable()->index();
            $table->string('name', 255);
            $table->string('legal_form', 32)->nullable();
            $table->string('caen_code', 8)->nullable();
            $table->string('caen_revision', 8)->nullable();
            // Restrict: a spelling a company points at is never deleted from under it.
            $table->foreignId('place_name_id')->nullable()->index()->constrained('ext_place_names');
            $table->string('address', 255)->nullable();
            $table->string('postal_code', 12)->nullable();
            $table->date('registered_at')->nullable();
            $table->date('dissolved_at')->nullable();
            $table->string('source', 32);
            $table->string('raw_object_key', 255)->nullable();
            $table->timestampTz('first_seen_at')->nullable();
            $table->timestampTz('missing_since')->nullable();
            $table->timestampsTz();

            // A principal activity's companies by registration number, read off the index alone: the CAEN search pages it.
            $table->index(['caen_code', 'reg_com', 'caen_revision'], 'ext_companies_by_caen');
        });

        // Search by name, accents and case aside — Postgres only; `kern_unaccent` comes from kern/legislation's
        // extensions, which the standalone binding installs before this runs.
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::unprepared('CREATE INDEX ext_companies_name_trgm ON ext_companies USING gin (kern_unaccent(lower(name)) gin_trgm_ops)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_companies');
    }
};
