<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `ext_company_source_runs` — the ledger of every ingestion run (ADR 0032): one row per attempt by a source,
 * so an operator can see, for each source, when it last ran, whether it succeeded, how much it wrote, which
 * published file it read — by id, name and the address it was downloaded from — and where that file is kept as
 * evidence. It is also how a bulk import knows whether the published file has changed since its last success:
 * it compares the catalogue's `resource_modified_at` against the newest success here, and skips the download when
 * nothing has moved.
 *
 * Global, owned by no tenant, like the record it feeds. `message` carries the error on a failure or a short
 * note on a skip. A few rows a day: one index, by source and time, answers every read (the latest runs, the
 * latest success, a file's last success).
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('ext_company_source_runs', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('source', 32);
            $table->string('status', 24);
            $table->string('resource_id', 64)->nullable();
            $table->string('resource_name', 255)->nullable();
            $table->string('resource_url', 2048)->nullable();
            $table->timestampTz('resource_modified_at')->nullable();
            $table->string('evidence_key', 255)->nullable();
            $table->unsignedBigInteger('rows_written')->default(0);
            $table->unsignedBigInteger('bytes')->nullable();
            $table->text('message')->nullable();
            $table->timestampTz('started_at');
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();

            $table->index(['source', 'started_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_company_source_runs');
    }
};
