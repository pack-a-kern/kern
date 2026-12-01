<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `ext_company_caen` — every activity a company is *authorised* for, from the ONRC `OD_CAEN_AUTORIZAT` file
 * (ADR 0032). This is the many side of the record: a company declares one principal activity (kept on
 * `ext_companies.caen_code`, from ANAF) but may be authorised for many, so this is a separate join table,
 * one row per (company, CAEN code, revision).
 *
 * The source keys by registration number, so this does too (`reg_com`) and joins to the company by it — the
 * alternative, resolving ~15 million rows to a CUI at import time, would need either a per-row lookup or the
 * whole register in memory. `caen_version` is ONRC's own `VER_CAEN_AUTORIZAT` marker, kept verbatim rather
 * than guessed into a revision; the authoritative Rev.2/Rev.3 split lives in `ext_caen_codes` and is reached
 * by joining on the code.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('ext_company_caen', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('reg_com', 32);
            $table->string('caen_code', 8);
            $table->string('caen_version', 8);
            $table->string('source', 32);
            $table->timestampsTz();

            $table->unique(['reg_com', 'caen_code', 'caen_version']);
            // "Which activities does this company have?" — read off reg_com.
            $table->index('reg_com');
            // "Which companies are authorised for this activity?" — read off the code.
            $table->index('caen_code');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_company_caen');
    }
};
