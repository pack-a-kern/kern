<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `ext_company_tax_status` — a company's live standing at ANAF (ADR 0032): whether it is VAT-registered,
 * on cash VAT or split VAT, inactive, enrolled in e-Factura and since when, and ANAF's word on its registration
 * (the standing of a company only ANAF knows). One row per CUI, the latest snapshot, taken when `checked_at`
 * says; fetched on demand and refreshed oldest-first in the background, never the whole register at once.
 *
 * A CUI ANAF does not find is remembered too — `found` false and no tax facts, which is why they are nullable —
 * so the background refresh does not ask for it again on every run. ANAF's raw answer is not kept: it carries
 * addresses and telephones, and a sole trader's name is a person's.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('ext_company_tax_status', static function (Blueprint $table): void {
            $table->string('cui', 16)->primary();
            $table->boolean('found')->default(true);
            $table->boolean('vat_payer')->nullable();
            $table->date('vat_since')->nullable();
            $table->boolean('cash_vat')->nullable();
            $table->boolean('split_vat')->nullable();
            $table->boolean('inactive')->nullable();
            $table->date('inactive_since')->nullable();
            $table->date('reactivated_at')->nullable();
            $table->boolean('efactura')->nullable();
            $table->date('efactura_since')->nullable();
            $table->string('registration_status', 16)->nullable();
            $table->timestampTz('checked_at');
            $table->string('source', 16);
            $table->timestampsTz();

            // The background refresh reads the oldest snapshots first.
            $table->index('checked_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_company_tax_status');
    }
};
