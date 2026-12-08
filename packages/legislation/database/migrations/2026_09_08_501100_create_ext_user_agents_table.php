<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * The browsers' `User-Agent`s the Browser card offers, read weekly from a published list
 * (`kern:sources:user-agents`), each with what it names: the engine, the system and the browser. The
 * card asks by engine and groups by system, off the index.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('ext_user_agents', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('user_agent', 512);
            $table->string('engine', 16);
            $table->string('system', 16);
            $table->string('browser', 16);
            $table->integer('version');

            // The list's own date, so a list already read is not read again.
            $table->timestampTz('published_at', 0);
            $table->timestampTz('created_at', 0)->nullable();
            $table->timestampTz('updated_at', 0)->nullable();

            $table->unique('user_agent', 'ext_user_agents_user_agent_unique');
            $table->index(['engine', 'system', 'browser', 'version'], 'user_agents_by_engine');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_user_agents');
    }
};
