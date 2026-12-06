<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `ext_place_names` — the place names the registers write, each spelling once, with the SIRUTA codes it
 * resolves to (ADR 0032): the county, and the administrative unit (municipality, town, commune or Bucharest
 * sector). ONRC writes "Vâlcea" / "Comuna Dăeşti", the Ministry "VÂLCEA" / "Dăeşti"; both are rows here, both
 * pointing at the same place. A company, a former registration, a payer and a SEAP party point at their
 * spelling (`place_name_id`) — some 60 000 rows for millions — so re-matching after SIRUTA changes rewrites only
 * this table. A spelling that does not resolve keeps null codes: a foreign address, an unknown locality.
 *
 * The codes are not foreign-key-constrained to `ext_siruta`: it loads on its own schedule, and its import
 * re-matches every spelling here once it has.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('ext_place_names', static function (Blueprint $table): void {
            $table->id();
            $table->string('county_name', 64);
            $table->string('locality_name', 120);
            // What a filter by county or locality reads: the spellings of a place.
            $table->unsignedInteger('county_siruta_code')->nullable()->index();
            $table->unsignedInteger('locality_siruta_code')->nullable()->index();
            $table->timestampsTz();

            $table->unique(['county_name', 'locality_name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_place_names');
    }
};
