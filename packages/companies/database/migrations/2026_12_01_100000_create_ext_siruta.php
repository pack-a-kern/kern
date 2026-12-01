<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `ext_siruta` — the official territorial nomenclature (INS SIRUTA): one row per administrative unit, from
 * a county down through its municipalities, towns, communes, the villages a commune holds and the sectors
 * a city is split into (ADR 0032). Public reference data, the same for everyone and owned by none.
 *
 * The hierarchy is a self-reference on `parent_code`; the county a unit belongs to is denormalised onto
 * `county_code`/`county_name` so a company can be grouped or filtered by county without walking the tree.
 * `region` carries the development region, for the coarser "zone" a map or a report groups by.
 *
 * Coordinates are nullable: they come from a second source (GeoNames) and only at locality level, enough
 * to pin a company on a map at the town it sits in. Latitude and longitude are text through a decimal
 * cast — degrees to six places, never a float.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('ext_siruta', function (Blueprint $table): void {
            // The SIRUTA code itself is the identity — stable, official, and what every other source
            // ultimately refers a place by.
            $table->unsignedInteger('siruta_code')->primary();
            $table->string('name', 120);
            $table->string('kind', 16);
            $table->unsignedInteger('parent_code')->nullable();
            $table->unsignedInteger('county_code')->nullable();
            $table->string('county_name', 64)->nullable();
            // The two-letter county plate code (B, CJ, TM…), handy for display and for joining other sets.
            $table->char('county_plate', 2)->nullable();
            $table->string('region', 48)->nullable();
            $table->string('latitude', 12)->nullable();
            $table->string('longitude', 12)->nullable();
            $table->timestampsTz();

            $table->index('parent_code');
            $table->index(['county_code', 'kind']);
            $table->index(['kind', 'name']);
        });

        // Search a locality by name, accents and case aside — Postgres only, as the rest of the record's
        // name searches are. `kern_unaccent` comes from kern/legislation's extensions; the standalone
        // binding installs it before this runs.
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::unprepared('CREATE INDEX ext_siruta_name_trgm ON ext_siruta USING gin (kern_unaccent(lower(name)) gin_trgm_ops)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_siruta');
    }
};
