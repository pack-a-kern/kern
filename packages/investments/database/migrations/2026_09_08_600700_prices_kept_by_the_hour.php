<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A price kept by the hour where its source gives one: a coin's, priced every hour, keeps each hour's
 * price instead of the day's last. `trading_hour` is that hour, 0 to 23 in UTC — the zone its
 * `trading_date` is in. A market that closes once a day keeps one price for the day, at hour 0.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('ext_instrument_prices', static function (Blueprint $table): void {
            $table->smallInteger('trading_hour')->default(0);
        });

        Schema::table('ext_instrument_prices', static function (Blueprint $table): void {
            $table->dropUnique('ext_instrument_prices_instrument_id_trading_date_unique');
            $table->unique(['instrument_id', 'trading_date', 'trading_hour'], 'ext_instrument_prices_instrument_day_hour_unique');
        });
    }

    public function down(): void
    {
        // A day keeps its last hour's price, as it did before hours were kept.
        DB::table('ext_instrument_prices as kept')
            ->whereExists(static fn ($later) => $later->from('ext_instrument_prices as later')
                ->whereColumn('later.instrument_id', 'kept.instrument_id')
                ->whereColumn('later.trading_date', 'kept.trading_date')
                ->whereColumn('later.trading_hour', '>', 'kept.trading_hour'))
            ->delete();

        Schema::table('ext_instrument_prices', static function (Blueprint $table): void {
            $table->dropUnique('ext_instrument_prices_instrument_day_hour_unique');
            $table->unique(['instrument_id', 'trading_date'], 'ext_instrument_prices_instrument_id_trading_date_unique');
        });

        Schema::table('ext_instrument_prices', static function (Blueprint $table): void {
            $table->dropColumn('trading_hour');
        });
    }
};
