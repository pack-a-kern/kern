<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When a government bond can be subscribed — "Perioada ofertei" in a Fidelis order's terms, the start and
 * end of the subscription period in a Tezaur prospectus. `ON_OFFER` lasts to the issue date, days after the
 * subscriptions close: these say when a person can still buy one.
 *
 * Null for a bond read before them, and for one whose order gives no period that reads. The orders of the
 * bonds still on offer are let go of as read, so the next import reads them again and dates them: a bond
 * issued already needs no date it can no longer be bought in.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('ext_financial_instruments', static function (Blueprint $table): void {
            $table->date('offer_starts_on')->nullable();
            $table->date('offer_ends_on')->nullable();
            $table->index(['offer_ends_on', 'offer_starts_on'], 'ext_financial_instruments_offer_period_index');
        });

        DB::table('ext_treasury_orders')
            ->whereIn('source_document_id', DB::table('ext_financial_instruments')->where('status', 'ON_OFFER')->whereNotNull('terms_document_id')->select('terms_document_id'))
            ->update(['parser_version' => null]);
    }

    public function down(): void
    {
        Schema::table('ext_financial_instruments', static function (Blueprint $table): void {
            $table->dropIndex('ext_financial_instruments_offer_period_index');
            $table->dropColumn(['offer_starts_on', 'offer_ends_on']);
        });
    }
};
