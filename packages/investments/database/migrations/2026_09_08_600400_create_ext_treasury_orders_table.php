<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * `ext_treasury_orders` — a Ministry of Finance order this package has read for its issues, and how many
 * it held (ADR 0025 §5). An order with none — one amending a prospectus — is recorded all the same, so no
 * order is read twice. The law itself is `kern/legislation`'s: deleting it removes this record with it,
 * and the next run reads it again if it is imported again.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('ext_treasury_orders', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('source_document_id');

            // Whether a programme was ever read: its first run searches every year.
            $table->string('programme', 16);
            $table->smallInteger('issues_count');
            $table->timestampTz('read_at', 0);
            $table->timestampTz('created_at', 0)->nullable();
            $table->timestampTz('updated_at', 0)->nullable();
            $table->json('skipped_issues')->nullable();
            $table->string('parser_version', 32)->nullable();

            $table->unique('source_document_id', 'ext_treasury_orders_source_document_id_unique');
            $table->index('programme', 'ext_treasury_orders_programme_index');
            $table->foreign('source_document_id', 'ext_treasury_orders_source_document_id_foreign')->references('id')->on('ext_source_documents')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_treasury_orders');
    }
};
