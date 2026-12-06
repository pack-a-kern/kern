<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Public procurement as SEAP publishes it through ADR's quarterly open data (ADR 0032), kept the way the
 * reports relate rather than flattened: a text that repeats — an authority, a winner, a CPV label, a procedure
 * type — is stored once and pointed at.
 *
 *  - `ext_seap_parties` — every authority and every winner, Romanian or foreign, once: a Romanian one by its CUI
 *    (which joins the companies register when it holds that CUI — by value, never a constraint), a foreign one
 *    by its own code as written, one with neither by its name. `party_key` is that identity. SEAP names no
 *    address, so a party points at the place its CUI's register gives (`place_name_id`).
 *  - `ext_seap_terms` — the short lists the reports draw from (notice type, procedure type, legislation,
 *    currency, …), one row per kind and label.
 *  - `ext_seap_cpv_codes` — the CPV codes the reports use, with their labels.
 *  - `ext_seap_procedures` — what an authority put out to tender: one row per initiation notice.
 *  - `ext_seap_procedure_lots` — the lots a procedure is divided into, each with its own name and estimated
 *    value (the report gives a row per lot; the procedure's total is on the procedure).
 *  - `ext_seap_contracts` — what was signed, **once**: its award notice, number, date and winners together
 *    (`contract_key`). The report gives a line per lot and winner, and a contract signed for several lots carries
 *    its whole value on each — Romsilva's 1663 (CAN1173907) is 256 150 lei on lots 27, 28 and 29 alike — so the
 *    lines are put back together ({@see \Kern\Companies\Sources\Seap\SeapContractAssembly}). An authority reuses
 *    a number within a notice, the same day, for different suppliers (CAN1124546's 10991.1 is Tunic Prod's, for
 *    34 lots, and Transcom Videle's, for two), so the number alone is not one. A contract names its procedure's
 *    notice even before (or without) that procedure being loaded, and is linked to it once it is — a 2026
 *    contract can belong to a 2025 procedure.
 *  - `ext_seap_contract_lots` — the lots a contract was signed for, each linked to its procedure's lot. A lot's
 *    own value is kept only when the report gave each lot its own; a repeated one is the contract's.
 *  - `ext_seap_contract_winners` — who signed it: a contract won jointly has a row per company.
 *  - `ext_seap_direct_acquisitions` — a direct purchase (`DA…`) or a direct-award notification (`DAN…`): one
 *    authority, one supplier, no procedure. Its value is checked: a later notice correcting it is
 *    `superseded_by_id` (the wrong one leaves every list and total), and a value over the configured limit that
 *    nothing corrects is `value_suspect` — shown, never summed
 *    ({@see \Kern\Companies\Sources\Seap\DirectAcquisitionValues}).
 *  - `ext_seap_contract_changes` — an amendment to a contract: what changed and the value before and after, in
 *    hundredths of the change's own currency (some are EUR or USD), hence `_minor`.
 *
 * Money is bani, dates are the report's own (no time of day). Every fact names the import run it was read in
 * (`source_run_id`), whose row names the file and where it is kept as evidence.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('ext_seap_parties', static function (Blueprint $table): void {
            $table->id();
            // `ro:<cui>`, `x:<foreign code>` or `n:<sha1 of the name>` — see SeapReferences::partyKey().
            $table->string('party_key', 64)->unique();
            // A company's contracts are its parties' — found by CUI.
            $table->string('cui', 16)->nullable()->index();
            $table->string('foreign_code', 32)->nullable();
            $table->string('name', 255);
            // A filter by place reads a place's parties.
            $table->foreignId('place_name_id')->nullable()->index()->constrained('ext_place_names')->nullOnDelete();
            $table->timestampsTz();
        });

        Schema::create('ext_seap_terms', static function (Blueprint $table): void {
            $table->id();
            $table->string('kind', 24);
            $table->string('label', 255);
            $table->unique(['kind', 'label']);
        });

        Schema::create('ext_seap_cpv_codes', static function (Blueprint $table): void {
            $table->string('code', 16)->primary();
            $table->string('label', 255);
        });

        Schema::create('ext_seap_procedures', static function (Blueprint $table): void {
            $table->id();
            $table->string('notice_no', 16)->unique();
            $table->foreignId('authority_id')->constrained('ext_seap_parties');
            $table->text('title')->nullable();
            $table->string('cpv_code', 16)->nullable();
            $table->foreign('cpv_code')->references('code')->on('ext_seap_cpv_codes');
            $table->foreignId('notice_type_id')->nullable()->constrained('ext_seap_terms');
            $table->foreignId('procedure_type_id')->nullable()->constrained('ext_seap_terms');
            $table->foreignId('status_id')->nullable()->constrained('ext_seap_terms');
            $table->foreignId('contract_type_id')->nullable()->constrained('ext_seap_terms');
            $table->foreignId('award_mode_id')->nullable()->constrained('ext_seap_terms');
            $table->boolean('sent_to_joue')->nullable();
            $table->boolean('has_lots')->nullable();
            $table->bigInteger('estimated_value_bani')->nullable();
            $table->foreignId('currency_id')->nullable()->constrained('ext_seap_terms');
            $table->date('published_at')->nullable();
            $table->foreignUuid('source_run_id')->constrained('ext_company_source_runs');
            $table->timestampsTz();
        });

        Schema::create('ext_seap_procedure_lots', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('procedure_id')->constrained('ext_seap_procedures')->cascadeOnDelete();
            $table->string('lot_no', 16);
            $table->text('title')->nullable();
            $table->bigInteger('estimated_value_bani')->nullable();
            $table->foreignUuid('source_run_id')->constrained('ext_company_source_runs');
            $table->timestampsTz();

            $table->unique(['procedure_id', 'lot_no']);
        });

        Schema::create('ext_seap_contracts', static function (Blueprint $table): void {
            $table->id();
            // The award notice, number, date and winners, as one key: what a contract is, read again.
            $table->string('contract_key', 40)->unique();
            // A notice's contracts are rewritten together when its file is read again.
            $table->string('award_notice_no', 16)->index();
            $table->string('contract_no', 64);
            // Linked to its procedure by this, once the procedure is loaded.
            $table->string('procedure_notice_no', 16)->nullable()->index();
            $table->foreignId('procedure_id')->nullable()->index()->constrained('ext_seap_procedures');
            $table->foreignId('authority_id')->constrained('ext_seap_parties');
            // Only a contract awarded without a call carries its own; the others take their lot's or procedure's.
            $table->text('title')->nullable();
            $table->string('cpv_code', 16)->nullable();
            $table->foreign('cpv_code')->references('code')->on('ext_seap_cpv_codes');
            $table->foreignId('notice_type_id')->nullable()->constrained('ext_seap_terms');
            $table->foreignId('procedure_type_id')->nullable()->constrained('ext_seap_terms');
            $table->foreignId('legislation_id')->nullable()->constrained('ext_seap_terms');
            $table->foreignId('award_mode_id')->nullable()->constrained('ext_seap_terms');
            $table->foreignId('contract_type_id')->nullable()->constrained('ext_seap_terms');
            $table->foreignId('award_criteria_id')->nullable()->constrained('ext_seap_terms');
            $table->foreignId('framework_id')->nullable()->constrained('ext_seap_terms');
            $table->date('contract_date')->nullable();
            $table->date('published_at')->nullable();
            $table->bigInteger('value_bani')->nullable();
            $table->foreignUuid('source_run_id')->constrained('ext_company_source_runs');
            $table->timestampsTz();

            // An authority's contracts, and a CPV code's, newest first, read off the index.
            $table->index(['authority_id', 'contract_date']);
            $table->index(['cpv_code', 'contract_date']);
        });

        Schema::create('ext_seap_contract_winners', static function (Blueprint $table): void {
            $table->foreignId('contract_id')->constrained('ext_seap_contracts')->cascadeOnDelete();
            // A supplier's contracts.
            $table->foreignId('party_id')->index()->constrained('ext_seap_parties');
            $table->primary(['contract_id', 'party_id']);
        });

        Schema::create('ext_seap_contract_lots', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('contract_id')->constrained('ext_seap_contracts')->cascadeOnDelete();
            $table->string('lot_no', 16);
            // A title search reaches a contract through its lots' names.
            $table->foreignId('procedure_lot_id')->nullable()->index()->constrained('ext_seap_procedure_lots');
            $table->bigInteger('value_bani')->nullable();

            $table->unique(['contract_id', 'lot_no']);
        });

        Schema::create('ext_seap_direct_acquisitions', static function (Blueprint $table): void {
            $table->id();
            $table->string('number', 16)->unique();
            $table->foreignId('authority_id')->constrained('ext_seap_parties');
            $table->foreignId('supplier_id')->nullable()->constrained('ext_seap_parties');
            $table->text('title')->nullable();
            $table->string('cpv_code', 16)->nullable();
            $table->foreign('cpv_code')->references('code')->on('ext_seap_cpv_codes');
            $table->foreignId('contract_type_id')->nullable()->constrained('ext_seap_terms');
            $table->boolean('eu_funded')->nullable();
            $table->foreignId('programme_id')->nullable()->constrained('ext_seap_terms');
            $table->bigInteger('value_bani')->nullable();
            $table->date('published_at')->nullable();
            $table->date('finalized_at')->nullable();
            $table->foreignId('superseded_by_id')->nullable()->constrained('ext_seap_direct_acquisitions')->nullOnDelete();
            $table->boolean('value_suspect')->default(false);
            $table->foreignUuid('source_run_id')->constrained('ext_company_source_runs');
            $table->timestampsTz();

            // A supplier's, an authority's and a CPV code's acquisitions, newest first, read off the index.
            $table->index(['supplier_id', 'finalized_at']);
            $table->index(['authority_id', 'finalized_at']);
            $table->index(['cpv_code', 'finalized_at']);
        });

        Schema::create('ext_seap_contract_changes', static function (Blueprint $table): void {
            $table->id();
            // The report names the contract by its award notice and number, not its lot: matched by those two.
            $table->string('award_notice_no', 16);
            $table->string('contract_no', 64);
            $table->foreignId('authority_id')->constrained('ext_seap_parties');
            $table->date('contract_date')->nullable();
            $table->text('description');
            $table->bigInteger('value_before_minor')->nullable();
            $table->bigInteger('value_after_minor')->nullable();
            $table->foreignId('currency_id')->nullable()->constrained('ext_seap_terms');
            $table->date('published_at')->nullable();
            // A report's changes have no key of their own: reloading the file replaces the rows its runs wrote.
            $table->foreignUuid('source_run_id')->index()->constrained('ext_company_source_runs');
            $table->timestampsTz();

            $table->index(['award_notice_no', 'contract_no']);
        });

        // A title search, accents and case aside — Postgres only; `kern_unaccent` comes from kern/legislation's
        // extensions, which the standalone binding installs before this runs. A contract's title is its own, its
        // lots' or its procedure's, so all three are searched.
        if (DB::connection()->getDriverName() === 'pgsql') {
            foreach (['ext_seap_procedures', 'ext_seap_procedure_lots', 'ext_seap_contracts', 'ext_seap_direct_acquisitions'] as $table) {
                DB::unprepared("CREATE INDEX {$table}_title_trgm ON {$table} USING gin (kern_unaccent(lower(title)) gin_trgm_ops)");
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_seap_contract_changes');
        Schema::dropIfExists('ext_seap_direct_acquisitions');
        Schema::dropIfExists('ext_seap_contract_lots');
        Schema::dropIfExists('ext_seap_contract_winners');
        Schema::dropIfExists('ext_seap_contracts');
        Schema::dropIfExists('ext_seap_procedure_lots');
        Schema::dropIfExists('ext_seap_procedures');
        Schema::dropIfExists('ext_seap_cpv_codes');
        Schema::dropIfExists('ext_seap_terms');
        Schema::dropIfExists('ext_seap_parties');
    }
};
