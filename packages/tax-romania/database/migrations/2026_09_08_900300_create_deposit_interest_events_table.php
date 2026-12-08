<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * A term deposit's own tables, all hanging off the `financial_accounts` row that *is* the deposit.
 *
 * ## Why there is no `deposits` table
 *
 * There was one, and it made a term deposit two rows. `financial_accounts` already had
 * `kind = TERM_DEPOSIT`, and `deposits` separately repeated `institution_name`, `currency_code` and
 * `opened_at` — so the same real-world thing could exist twice, once, or inconsistently: a
 * TERM_DEPOSIT account with no deposit behind it, or a deposit belonging to no account. Nothing in
 * the schema prevented either.
 *
 * Now there is one account per account, and what makes a deposit a deposit lives in `deposit_terms`
 * — a **1:1 extension keyed by the account's own id**.
 *
 * ## Why an extension table rather than nullable columns on the account
 *
 * Nullable columns would let a current account carry a maturity date and a day-count convention,
 * which is meaningless, and nothing would object. Here the constraint is structural: terms exist or
 * they do not, `account_id` is the primary key so there can never be two sets, and the interest
 * engine's inputs sit together in one row that is either wholly present or wholly absent. The rule
 * "a TERM_DEPOSIT account must have terms, any other kind must not" becomes a single check rather
 * than eight.
 *
 * ## The drops
 *
 * `dropIfExists` on the old shape runs first and no-ops on a fresh database. It is there for
 * development databases created before this change: the product has no production data and the
 * owner asked to discard rather than migrate, so those three tables are rebuilt rather than
 * back-filled. Every *rule* survives — full-term schedule at opening, immutable paid events,
 * unbroken rate coverage — only the storage shape changed.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('deposit_interest_events', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tax_subject_id');
            $table->uuid('account_id');
            $table->date('accrual_from');
            $table->date('accrual_to');
            $table->char('currency_code', 3);
            $table->bigInteger('gross_interest_minor');
            $table->bigInteger('withholding_minor')->nullable();
            $table->bigInteger('net_interest_minor');

            // Set = realised and settled. A row with `paid_at` is never recalculated.
            $table->date('paid_at')->nullable();
            $table->uuid('transaction_id')->nullable();
            $table->string('calculation_version');

            // The FX provenance chain for a non-RON deposit (`BLUEPRINT.md` §7.5): amount, rate,
            // date, source and method recorded together, pointing at the exact published document
            // the rate came from. Null for a RON deposit, and null for a period whose accrual date
            // has no published rate yet.
            $table->string('fx_rate_decimal', 32)->nullable();
            $table->date('fx_rate_date')->nullable();
            $table->string('fx_source_code')->nullable();
            $table->string('fx_method')->nullable();
            $table->char('fx_content_sha256', 64)->nullable();
            $table->uuid('fx_source_document_version_id')->nullable();
            $table->bigInteger('ron_equivalent_minor')->nullable();

            $table->unique(['account_id', 'accrual_from', 'accrual_to'], 'deposit_interest_events_account_id_accrual_from_accrual_to_uniq');
            $table->index(['account_id', 'accrual_from'], 'deposit_interest_events_account_id_accrual_from_index');
            $table->index('tax_subject_id', 'deposit_interest_events_tax_subject_id_index');
            $table->index('transaction_id', 'deposit_interest_events_transaction_id_index');
            $table->foreign('account_id', 'deposit_interest_events_account_id_foreign')->references('id')->on('financial_accounts')->cascadeOnDelete();
            $table->foreign('fx_source_document_version_id', 'deposit_interest_events_fx_source_document_version_id_foreign')->references('id')->on('ext_source_document_versions')->nullOnDelete();
            $table->foreign('tax_subject_id', 'deposit_interest_events_tax_subject_id_foreign')->references('id')->on('tax_subjects')->cascadeOnDelete();
            $table->foreign('transaction_id', 'deposit_interest_events_transaction_id_foreign')->references('id')->on('financial_transactions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deposit_interest_events');
    }
};
