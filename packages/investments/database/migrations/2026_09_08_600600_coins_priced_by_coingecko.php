<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Coins, priced by CoinGecko, as instruments of their own kind (`CRYPTO`, market `COINGECKO`).
 *
 * - `symbol` widens to hold CoinGecko's id — `wrapped-bitcoin` — the one name a coin has there that no other
 *   shares; a coin's ticker is not one, many coins answer to the same three letters.
 * - `ticker` is that short name, shown beside the coin's: `BTC`.
 * - `market_rank` is the coin's place by market value, as CoinGecko last listed it: the crypto list's
 *   order. Null for a coin no longer among those listed, and for every other kind.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('ext_financial_instruments', static function (Blueprint $table): void {
            $table->string('symbol', 100)->nullable()->change();
            $table->string('ticker', 32)->nullable();
            $table->integer('market_rank')->nullable();
            $table->index(['kind', 'market_rank'], 'ext_financial_instruments_kind_market_rank_index');
        });
    }

    public function down(): void
    {
        Schema::table('ext_financial_instruments', static function (Blueprint $table): void {
            $table->dropIndex('ext_financial_instruments_kind_market_rank_index');
            $table->dropColumn(['ticker', 'market_rank']);
            $table->string('symbol', 16)->nullable()->change();
        });
    }
};
