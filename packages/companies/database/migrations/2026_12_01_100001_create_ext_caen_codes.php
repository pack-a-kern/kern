<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `ext_caen_codes` — the activity nomenclature, one row per class in each revision it belongs to
 * (ADR 0032). Both Rev.2 and Rev.3 live here at once, told apart by `revision`, because a company's code
 * may be in either during the transition. Public reference data, owned by none.
 *
 * The tree within a revision is a self-reference on `parent_code` (a class's group, a group's division, a
 * division's section). The natural key is the pair (revision, code); the uuid is only so other rows and
 * Eloquent have a single column to hold.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('ext_caen_codes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('revision', 8);
            $table->string('code', 8);
            $table->string('kind', 16);
            $table->string('parent_code', 8)->nullable();
            $table->string('label', 255);
            $table->timestampsTz();

            $table->unique(['revision', 'code']);
            $table->index(['revision', 'parent_code']);
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::unprepared('CREATE INDEX ext_caen_codes_label_trgm ON ext_caen_codes USING gin (kern_unaccent(lower(label)) gin_trgm_ops)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_caen_codes');
    }
};
