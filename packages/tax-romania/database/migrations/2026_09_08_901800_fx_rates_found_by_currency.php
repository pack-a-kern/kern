<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * A currency's rates over a span — a month's average, the days before a payment — read through an index
 * led by the source and the currency. The unique key (source, day, currency) is led by the day, so a span
 * read every currency's rates for each of its days and kept one.
 */
return new class () extends Migration {
    private const string INDEX = 'ext_fx_rates_source_currency_date_index';

    public function up(): void
    {
        Schema::table('ext_fx_rates', static function (Blueprint $table): void {
            $table->index(['official_source_id', 'currency_code', 'rate_date'], self::INDEX);
        });
    }

    public function down(): void
    {
        Schema::table('ext_fx_rates', static function (Blueprint $table): void {
            $table->dropIndex(self::INDEX);
        });
    }
};
