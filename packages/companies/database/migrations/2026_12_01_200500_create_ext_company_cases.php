<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `ext_company_cases` — a company's court cases, kept as non-personal facts only (ADR 0032): the case
 * number, its court and subject, stage and category, the count of parties and the company's own role. No
 * party name is stored — the courts' portal carries natural persons, and the record holds none of them — nor
 * the portal's raw answer, which names them all.
 *
 * Keyed to a company by the CUI we searched for (the portal has no CUI of its own); `(cui, case_number)`
 * is unique, so re-fetching a company updates its cases rather than duplicating them.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('ext_company_cases', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('cui', 16);
            $table->string('case_number', 64);
            $table->string('institution', 120)->nullable();
            $table->string('object', 500)->nullable();
            $table->string('stage', 120)->nullable();
            $table->string('category', 120)->nullable();
            $table->timestampTz('case_date')->nullable();
            $table->timestampTz('modified_at')->nullable();
            $table->unsignedInteger('party_count');
            $table->string('company_role', 80)->nullable();
            $table->string('source', 16);
            $table->timestampsTz();

            $table->unique(['cui', 'case_number']);
            // A company's cases, newest first.
            $table->index(['cui', 'case_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_company_cases');
    }
};
