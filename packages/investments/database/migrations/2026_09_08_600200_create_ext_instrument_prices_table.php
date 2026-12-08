<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * `ext_instrument_prices` — one row per instrument per trading day (ADR 0025 §2), under the date BVB
 * prints beside the price: a day the exchange is closed shows the last trading day, and adds nothing.
 *
 * `price` is per unit for a share and percent of face value for a bond, as BVB lists them. `evidence_id`
 * is the page it was read from, kept by `kern/legislation`.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('ext_instrument_prices', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('instrument_id');
            $table->date('trading_date');
            $table->string('price', 32);
            $table->string('change_percent', 32)->nullable();
            $table->timestampTz('priced_at', 0);
            $table->uuid('evidence_id');
            $table->timestampTz('created_at', 0)->nullable();
            $table->timestampTz('updated_at', 0)->nullable();

            $table->unique(['instrument_id', 'trading_date'], 'ext_instrument_prices_instrument_id_trading_date_unique');
            $table->index('trading_date', 'ext_instrument_prices_trading_date_index');
            $table->foreign('evidence_id', 'ext_instrument_prices_evidence_id_foreign')->references('id')->on('ext_source_document_versions');
            $table->foreign('instrument_id', 'ext_instrument_prices_instrument_id_foreign')->references('id')->on('ext_financial_instruments');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_instrument_prices');
    }
};
