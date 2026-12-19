<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Every question asked of `ext_instrument_prices` names its instrument, and the unique key (instrument,
 * day, hour) answers it. The index on the day alone answered none of them — and, offered to the planner,
 * was the one it took for each day's close, probing it once a row. Gone, as is what each hourly price
 * cost to write it.
 */
return new class () extends Migration {
    private const string INDEX = 'ext_instrument_prices_trading_date_index';

    public function up(): void
    {
        Schema::table('ext_instrument_prices', static function (Blueprint $table): void {
            $table->dropIndex(self::INDEX);
        });
    }

    public function down(): void
    {
        Schema::table('ext_instrument_prices', static function (Blueprint $table): void {
            $table->index('trading_date', self::INDEX);
        });
    }
};
