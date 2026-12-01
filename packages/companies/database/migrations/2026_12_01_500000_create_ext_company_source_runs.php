<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `ext_company_source_runs` — the ledger of every ingestion run (ADR 0032): one row per attempt by a source,
 * so an operator can see, for each source, when it last ran, whether it succeeded, how much it wrote, which
 * published file it read and where that file is kept as evidence. It is also how a bulk import knows whether
 * the published file has changed since its last success: it compares the catalogue's `resource_modified_at`
 * against the newest success here, and skips the download when nothing has moved.
 *
 * Global, owned by no tenant, like the record it feeds. `message` carries the error on a failure or a short
 * note on a skip. Indexed by source and time so the latest run, and the latest success, are one row away.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('ext_company_source_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('source', 32);
            $table->string('status', 24);
            $table->string('resource_id', 64)->nullable();
            $table->timestampTz('resource_modified_at')->nullable();
            $table->string('evidence_key', 255)->nullable();
            $table->unsignedBigInteger('rows_written')->default(0);
            $table->unsignedBigInteger('bytes')->nullable();
            $table->text('message')->nullable();
            $table->timestampTz('started_at');
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();

            // The latest run, and the latest success, for a source — each read off the index, not sorted whole.
            $table->index(['source', 'started_at']);
            $table->index(['source', 'status', 'resource_modified_at'], 'source_runs_success_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_company_source_runs');
    }
};
