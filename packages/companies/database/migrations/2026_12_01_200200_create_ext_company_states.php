<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ONRC's states as ONRC publishes them. A company carries **several** states at once — "funcțiune" and "sediu
 * expirat", "faliment" and "sub incidența Legii nr. 85/2014" (375 283 companies in the 2026 file) — so they
 * are a set per registration, not one word on its row:
 *
 * - `ext_company_states` — the decoder, `N_STARE_FIRMA`: each code, ONRC's phrase, the standing it reduces
 *   to, and whether it is a *state* of the company (the 1xxx family) or a *mention* beside it (the 2xxx
 *   family — an expired office lease, an unfiled balance sheet).
 * - `ext_company_state_codes` — `OD_STARE_FIRMA`: which codes each registration number holds. Its key is the
 *   whole row, so a new edition is applied as a difference (add the new pairs, remove the gone ones), and a
 *   company's standing is read off it.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('ext_company_states', static function (Blueprint $table): void {
            $table->smallInteger('code')->primary();
            $table->string('label', 255);
            $table->string('status', 16);
            $table->boolean('main');
        });

        Schema::create('ext_company_state_codes', static function (Blueprint $table): void {
            $table->string('reg_com', 24);
            $table->smallInteger('code');
            $table->primary(['reg_com', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_company_state_codes');
        Schema::dropIfExists('ext_company_states');
    }
};
