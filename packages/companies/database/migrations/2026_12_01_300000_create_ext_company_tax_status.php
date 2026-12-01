<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `ext_company_tax_status` — a company's live standing at ANAF (ADR 0032): whether it is VAT-registered,
 * on cash VAT or split VAT, inactive, and enrolled in e-Invoice. One row per CUI, the latest snapshot;
 * it is fetched on demand when a company is looked at and kept only until it is older than its configured
 * life, so the whole register is never swept. `checked_at` is when the snapshot was taken.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('ext_company_tax_status', function (Blueprint $table): void {
            $table->string('cui', 16)->primary();
            $table->boolean('vat_payer');
            $table->date('vat_since')->nullable();
            $table->boolean('cash_vat');
            $table->boolean('split_vat');
            $table->boolean('inactive');
            $table->date('inactive_since')->nullable();
            $table->date('reactivated_at')->nullable();
            $table->boolean('efactura');
            $table->timestampTz('checked_at');
            $table->string('source', 16);
            $table->string('raw_object_key', 255)->nullable();
            $table->timestampsTz();

            $table->index('checked_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_company_tax_status');
    }
};
