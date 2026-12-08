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

        Schema::create('deposit_terms', static function (Blueprint $table): void {
            // The account *is* the deposit. No surrogate id: a second row for the same account is
            // not a state this table should be able to represent.
            $table->uuid('account_id')->primary();
            $table->uuid('tax_subject_id');

            // Where the money came from — another account of the same subject, and optional because
            // a deposit funded from outside this system is still a deposit.
            $table->uuid('funding_account_id')->nullable();

            // Integer minor units. Never a float: this figure multiplies into a tax return.
            $table->bigInteger('principal_minor');

            // `opened_at`, `currency_code` and `institution_name` are deliberately absent — they are
            // the account's, and duplicating them here is exactly the split this migration removes.
            $table->date('maturity_at');
            $table->string('rate_type');
            $table->string('interest_method');
            $table->string('payment_frequency');
            $table->string('day_count_convention');
            $table->timestampTz('created_at', 0)->nullable();
            $table->timestampTz('updated_at', 0)->nullable();
            $table->char('currency_code', 3)->nullable();
            $table->date('starts_at')->nullable();
            $table->uuid('funding_transaction_id')->nullable();
            $table->uuid('settlement_transaction_id')->nullable();
            $table->date('closed_at')->nullable();
            $table->uuid('bank_id')->nullable();

            $table->index('funding_transaction_id', 'deposit_terms_funding_transaction_id_index');
            $table->index('maturity_at', 'deposit_terms_maturity_at_index');
            $table->index('settlement_transaction_id', 'deposit_terms_settlement_transaction_id_index');
            $table->index('tax_subject_id', 'deposit_terms_tax_subject_id_index');
            $table->foreign('account_id', 'deposit_terms_account_id_foreign')->references('id')->on('financial_accounts')->cascadeOnDelete();
            $table->foreign('bank_id', 'deposit_terms_bank_id_foreign')->references('id')->on('ext_banks')->restrictOnDelete();
            $table->foreign('funding_account_id', 'deposit_terms_funding_account_id_foreign')->references('id')->on('financial_accounts')->nullOnDelete();
            $table->foreign('funding_transaction_id', 'deposit_terms_funding_transaction_id_foreign')->references('id')->on('financial_transactions')->nullOnDelete();
            $table->foreign('settlement_transaction_id', 'deposit_terms_settlement_transaction_id_foreign')->references('id')->on('financial_transactions')->nullOnDelete();
            $table->foreign('tax_subject_id', 'deposit_terms_tax_subject_id_foreign')->references('id')->on('tax_subjects')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deposit_terms');
    }
};
