<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * Which watch read a law in, and the acts a person deleted and asked the watches to pass over.
 *
 * `found_by_watch_id` is what lets the laws screen show what one watch brought in, and its delete offer to
 * ignore the act from then on; a watch removed leaves its laws, found by nobody now. `ext_ignored_acts` is
 * by the portal's id of the act, the only thing a watch's search knows of it before reading it; its title
 * is the public act's, kept so the list says what it is. Reading the act again by hand takes it off.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('ext_ignored_acts', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('portal_document_id');
            $table->text('title');
            $table->uuid('ignored_by')->nullable();
            $table->timestampTz('created_at', 0)->nullable();
            $table->timestampTz('updated_at', 0)->nullable();

            $table->unique('portal_document_id', 'ext_ignored_acts_portal_document_id_unique');
            $table->index('created_at', 'ext_ignored_acts_created_at_index');
            $table->foreign('ignored_by', 'ext_ignored_acts_ignored_by_foreign')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_ignored_acts');
    }
};
