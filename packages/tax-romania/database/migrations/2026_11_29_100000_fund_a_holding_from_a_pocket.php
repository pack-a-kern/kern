<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A purchase can say which account's money paid for it, the way a deposit's terms name a funding account.
 *
 * Until now a bought lot recorded no outgoing money: its live value was added to the overview while the
 * cash that bought it was never taken from any account, so holding anything overstated net worth by its
 * cost until it was sold. `funding_transaction_id` links the lot to the one outgoing `TRANSFER` written
 * on the funding account when it is named — the same link `deposit_terms.funding_transaction_id` is, read
 * the same way by {@see \Kern\TaxRomania\Wallet\Queries\WalletQuery}: money that left but is still the
 * taxpayer's, so it lifts the funding account and nets against the money moved out of reach, and is never
 * counted as spending. Nullable, because a lot bought from an account this installation never tracked has
 * no movement to record — the one case where the total legitimately jumps, as a deposit's does.
 *
 * `nullOnDelete`: if the funding transaction is ever removed, the lot simply goes back to being unfunded;
 * the holding itself is unaffected.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('investment_lots', function (Blueprint $table): void {
            $table->foreignUuid('funding_transaction_id')
                ->nullable()
                ->after('fees_minor')
                ->constrained('financial_transactions')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('investment_lots', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('funding_transaction_id');
        });
    }
};
