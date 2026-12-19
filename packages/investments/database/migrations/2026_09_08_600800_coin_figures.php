<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A coin's figures as CoinGecko's daily listing last gave them — its market value, a day's volume and
 * range, its supply and its all-time high — kept whole beside it. Null for every other kind, and for a
 * coin not yet listed.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('ext_financial_instruments', static function (Blueprint $table): void {
            $table->json('coin_figures')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ext_financial_instruments', static function (Blueprint $table): void {
            $table->dropColumn('coin_figures');
        });
    }
};
