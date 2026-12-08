<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * `ext_issuer_profiles` — a company as its BVB page last showed it: its shareholders' meetings and who
 * holds its shares (ADR 0025 §2). One per issuer, not per instrument: a company with shares and bonds
 * has one profile. Read only when asked for, never by a schedule.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('ext_issuer_profiles', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('issuer_key', 16);
            $table->json('meetings');
            $table->json('shareholders');

            // The day the company reported that structure as of, when its page says.
            $table->date('shareholders_as_of')->nullable();
            $table->timestampTz('read_at', 0);
            $table->uuid('evidence_id');
            $table->timestampTz('created_at', 0)->nullable();
            $table->timestampTz('updated_at', 0)->nullable();
            $table->string('market_cap', 32)->nullable();
            $table->string('price_earnings', 32)->nullable();
            $table->string('price_book', 32)->nullable();
            $table->string('earnings_per_share', 32)->nullable();
            $table->string('dividend_yield', 32)->nullable();
            $table->string('last_dividend', 32)->nullable();
            $table->string('week52_high', 32)->nullable();
            $table->string('week52_low', 32)->nullable();
            $table->string('face_value', 32)->nullable();
            $table->string('share_capital', 32)->nullable();
            $table->smallInteger('last_dividend_year')->nullable();
            $table->bigInteger('shares_total')->nullable();
            $table->date('trading_since')->nullable();
            $table->string('segment', 64)->nullable();
            $table->string('category', 64)->nullable();
            $table->json('financial_calendar')->nullable();
            $table->string('bid', 32)->nullable();
            $table->string('ask', 32)->nullable();
            $table->string('coupon_rate', 32)->nullable();
            $table->string('yield_to_maturity', 32)->nullable();
            $table->string('issue_value', 32)->nullable();
            $table->bigInteger('units_issued')->nullable();
            $table->string('logo_path')->nullable();
            $table->string('logo_mime', 64)->nullable();
            $table->string('logo_etag', 64)->nullable();

            $table->unique('issuer_key', 'ext_issuer_profiles_issuer_key_unique');
            $table->foreign('evidence_id', 'ext_issuer_profiles_evidence_id_foreign')->references('id')->on('ext_source_document_versions');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_issuer_profiles');
    }
};
