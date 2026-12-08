<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * `ext_law_watches` — a search of legislatie.just.ro run again and again, each new act it finds read as a
 * law: the Fidelis and Tezaur orders, the minimum-wage decisions, a search a person asked to keep.
 *
 * A package's watch is declared in its configuration and mirrored here by `key` (`declared_by` names the
 * package); one gone from the configuration is removed. A person's watch has no key and is theirs
 * (`created_by`), gone with the account. Each runs every `every_hours`, from `next_run_at` — the hourly
 * task picks only those due, by that index.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('ext_law_watches', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('key', 64)->nullable();
            $table->string('declared_by', 64)->nullable();
            $table->uuid('created_by')->nullable();
            $table->string('search_words', 200);
            $table->string('act_type', 32);

            // A delimited PCRE pattern a title must match; none, every act the search finds.
            $table->string('title_pattern', 300)->nullable();
            $table->smallInteger('first_year');
            $table->smallInteger('every_hours');
            $table->boolean('enabled');
            $table->timestampTz('next_run_at', 0);
            $table->timestampTz('last_run_at', 0)->nullable();
            $table->timestampTz('created_at', 0)->nullable();
            $table->timestampTz('updated_at', 0)->nullable();
            $table->json('last_summary')->nullable();
            $table->timestampTz('run_requested_at', 0)->nullable();

            $table->unique('key', 'ext_law_watches_key_unique');
            $table->index('created_by', 'ext_law_watches_created_by_index');
            $table->index(['enabled', 'next_run_at'], 'ext_law_watches_enabled_next_run_at_index');
            $table->foreign('created_by', 'ext_law_watches_created_by_foreign')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_law_watches');
    }
};
