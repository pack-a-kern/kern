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

        Schema::create('deposit_rate_periods', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tax_subject_id');
            $table->uuid('account_id');
            $table->date('valid_from');

            // Null = still in effect, the same convention `fiscal_parameter_versions.valid_until`
            // uses. Periods must cover the deposit's whole life with no gap and no overlap.
            $table->date('valid_to')->nullable();

            // ⚠ Text, like every rate column in this codebase: never `orderBy`, range-compare or
            // aggregate it in SQL — it compares lexicographically. Filter on the typed dates, load,
            // and compare through `Decimal`.
            $table->string('annual_rate_decimal', 32);

            $table->index(['account_id', 'valid_from'], 'deposit_rate_periods_account_id_valid_from_index');
            $table->index('tax_subject_id', 'deposit_rate_periods_tax_subject_id_index');
            $table->foreign('account_id', 'deposit_rate_periods_account_id_foreign')->references('id')->on('financial_accounts')->cascadeOnDelete();
            $table->foreign('tax_subject_id', 'deposit_rate_periods_tax_subject_id_foreign')->references('id')->on('tax_subjects')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deposit_rate_periods');
    }
};
