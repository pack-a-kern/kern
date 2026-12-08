<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * What a person holds of the market (ADR 0025 §2, §9): `investment_lots`, one row per purchase, and what
 * each lot was owed and credited — the tables an `INVESTMENTS` account's movements come from.
 *
 * **`investment_lots`** — each purchase on its own, because the tax on a share's gain depends on how long
 * each purchase was held. Selling part of a lot splits it: the units sold close in a row of their own, the
 * rest stay open, so each row is one fact. Units, prices and fees are plain, as amounts are in
 * `financial_transactions` — not identifying on their own, and summed and sorted in the database. Units and
 * prices are decimals held as text, computed with `ext-bcmath`: a SQLite `decimal` is a float.
 *
 * `external_ref` is the broker's own id for the position, once a broker is integrated: encrypted under the
 * subject's key, and found again by its blind index — never decrypted to compare. Unique per place, so a
 * broker that reports a position twice adopts the lot it already has. Both databases let a unique index
 * hold any number of nulls, so a lot typed by hand, which has none, needs no condition.
 *
 * `instrument_id` is indexed on its own as well: the nightly tasks find every lot of an instrument across
 * taxpayers, which the (`tax_subject_id`, `instrument_id`) index cannot answer.
 *
 * **`investment_lot_payouts`** — a coupon, a dividend or a repayment one lot was owed, as it was credited:
 * gross, the tax withheld at source where there is one, net, and the transaction the net became. One per
 * lot and payout, which is what makes the nightly task safe to run twice. In the lot's currency, with the
 * BNR conversion beside it as a deposit's interest carries one (`deposit_interest_events`).
 *
 * **`investment_payout_reminders`** — which reminders before a coupon or a repayment have gone out: one per
 * account, payout and distance (`wallet.deposit.reminder_days`), as `deposit_maturity_reminders` does for
 * a deposit.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('investment_payout_reminders', static function (Blueprint $table): void {
            $table->uuid('financial_account_id');
            $table->uuid('payout_id');
            $table->uuid('tax_subject_id');
            $table->smallInteger('days_before');
            $table->timestampTz('sent_at', 0);
            $table->primary(['financial_account_id', 'payout_id', 'days_before']);

            $table->index('tax_subject_id', 'investment_payout_reminders_tax_subject_id_index');
            $table->foreign('financial_account_id', 'investment_payout_reminders_financial_account_id_foreign')->references('id')->on('financial_accounts')->cascadeOnDelete();
            $table->foreign('payout_id', 'investment_payout_reminders_payout_id_foreign')->references('id')->on('ext_instrument_payouts');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('investment_payout_reminders');
    }
};
