<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * `ext_portal_searches` — a search of legislatie.just.ro, read a page a job (ADR 0024).
 *
 * Public data only: the query and the acts the portal listed for it, as the Official Gazette titles
 * them. `user_id` is whoever started it, and the search goes with the account; a search started by
 * another package's job has none. Rows are kept for `legislation.portal_search.keep_hours` and removed
 * when their owner starts the next search, so the table holds what someone may still be reading.
 *
 * `last_links` is the links the last page read listed — what tells the next page that adds nothing
 * from one that does, the way the service answers past its last page.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('ext_portal_searches', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id')->nullable();
            $table->json('query');
            $table->string('status', 16);
            $table->smallInteger('pages_read')->default('0');
            $table->json('acts');
            $table->json('last_links');
            $table->string('failure', 64)->nullable();
            $table->timestampTz('finished_at', 0)->nullable();
            $table->timestampTz('created_at', 0)->nullable();
            $table->timestampTz('updated_at', 0)->nullable();
            $table->integer('retries')->default(0);

            $table->index('created_at', 'ext_portal_searches_created_at_index');
            $table->index(['user_id', 'status'], 'ext_portal_searches_user_id_status_index');
            $table->foreign('user_id', 'ext_portal_searches_user_id_foreign')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_portal_searches');
    }
};
