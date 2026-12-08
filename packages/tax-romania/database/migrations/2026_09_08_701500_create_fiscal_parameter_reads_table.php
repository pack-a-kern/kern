<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * What a reading of the law found nothing for.
 *
 * A value missing for a year is two different things — the law of that year does not state it, as
 * rent had no quota of expenses in 2023, or nothing was asked because no model could be reached —
 * and a screen showing both as an empty cell says neither. A row here is the first: read, and the
 * law does not say. `UNREAD` is the second, and is work still to do.
 *
 * One row per value and year, replaced by the next reading and deleted the moment a value is
 * proposed for that year: nothing here outlives what it explains.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('fiscal_parameter_reads', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('fiscal_parameter_id');
            $table->smallInteger('year');

            // ParameterReadOutcome: NOT_IN_LAW, UNREAD.
            $table->string('outcome', 16);
            $table->string('model')->nullable();
            $table->timestampTz('read_at', 0);
            $table->timestampTz('created_at', 0)->nullable();
            $table->timestampTz('updated_at', 0)->nullable();

            $table->unique(['fiscal_parameter_id', 'year'], 'fiscal_parameter_reads_fiscal_parameter_id_year_unique');
            $table->foreign('fiscal_parameter_id', 'fiscal_parameter_reads_fiscal_parameter_id_foreign')->references('id')->on('fiscal_parameters')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fiscal_parameter_reads');
    }
};
