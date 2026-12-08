<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * `ext_instrument_payouts` — one row per payment per unit: a coupon, the repayment of the face value, a
 * dividend (ADR 0025 §2). They are one thing: an amount per unit, owed to whoever holds the unit on one
 * date and paid on another. A coupon known only by its rate has no amount until it is computed.
 *
 * Read again, a payout changes nothing: one per instrument, kind and payment date.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('ext_instrument_payouts', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('instrument_id');
            $table->string('kind', 16);
            $table->date('period_start')->nullable();
            $table->date('period_end')->nullable();
            $table->date('ex_date')->nullable();
            $table->date('record_date')->nullable();
            $table->date('payment_date');
            $table->string('amount_per_unit', 32)->nullable();
            $table->string('rate', 32)->nullable();
            $table->smallInteger('financial_year')->nullable();
            $table->string('status', 16);
            $table->string('source', 16);
            $table->timestampTz('created_at', 0)->nullable();
            $table->timestampTz('updated_at', 0)->nullable();

            $table->unique(['instrument_id', 'kind', 'payment_date'], 'ext_instrument_payouts_instrument_id_kind_payment_date_unique');
            $table->index(['kind', 'ex_date'], 'ext_instrument_payouts_kind_ex_date_index');
            $table->index('payment_date', 'ext_instrument_payouts_payment_date_index');
            $table->foreign('instrument_id', 'ext_instrument_payouts_instrument_id_foreign')->references('id')->on('ext_financial_instruments');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_instrument_payouts');
    }
};
