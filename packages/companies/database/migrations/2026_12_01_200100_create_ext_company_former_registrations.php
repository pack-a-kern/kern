<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `ext_company_former_registrations` — the registrations a company held before the one it lives under. ONRC
 * lists a CUI once per registration number it ever held: a company that moved county was struck out of the old
 * county's register and entered in the new one, under the same CUI — SENSIBLU SRL, J40/3006/1997 (București,
 * radiată), is DR.MAX S.R.L., J2007000673234 (Ilfov) today. 95 158 CUIs are listed more than once in the 2026
 * file.
 *
 * The company keeps the registration it lives under (`ext_companies`); every other one is kept here, as ONRC
 * gives it, so a page can say what the company was called and where. Its standing is read off its own number in
 * `ext_company_state_codes`, as the company's is. ONRC gives no date a registration ended: only when each began.
 * Rewritten whole on each import of the firm register — a few hundred thousand rows, not millions.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('ext_company_former_registrations', static function (Blueprint $table): void {
            $table->id();
            $table->string('cui', 16)->index();
            $table->string('reg_com', 24)->nullable();
            $table->string('name', 255);
            $table->string('legal_form', 32)->nullable();
            $table->foreignId('place_name_id')->nullable()->index()->constrained('ext_place_names');
            $table->string('address', 255)->nullable();
            $table->string('postal_code', 12)->nullable();
            $table->date('registered_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_company_former_registrations');
    }
};
