<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * `ext_financial_instruments` — one row per security: a Fidelis or Tezaur issue, a listed bond, a share
 * (ADR 0025 §2). Public market data, the same for every user and owned by none.
 *
 * Each identity is unique where it exists — an ISIN; a Tezaur issue code within its programme; a symbol
 * within its market — and absent where it does not: Tezaur has no ISIN, an unlisted issue no market.
 * Both databases let a unique index hold any number of nulls, so none needs a condition.
 *
 * Decimals are text (`Kern\Investments\Casts\Decimal`); money is integer minor units.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('ext_financial_instruments', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('kind', 16);
            $table->string('programme', 16)->nullable();
            $table->char('isin', 12)->nullable();
            $table->string('symbol', 16)->nullable();
            $table->string('issue_code', 16)->nullable();
            $table->string('name', 200);
            $table->string('issuer_name', 200);
            $table->char('currency', 3);
            $table->string('face_value', 32)->nullable();
            $table->string('rate', 32)->nullable();
            $table->date('issue_date')->nullable();
            $table->date('maturity_date')->nullable();
            $table->string('market', 16)->nullable();
            $table->string('status', 16);

            // From the Ministry of Finance's spreadsheets: what an issue raised and from how many.
            $table->bigInteger('subscribed_value_minor')->nullable();
            $table->integer('subscriptions_count')->nullable();
            $table->timestampTz('subscriptions_read_at', 0)->nullable();

            // Where the terms were read: the order, a legislation document.
            $table->uuid('terms_document_id')->nullable();
            $table->timestampTz('listing_read_at', 0)->nullable();
            $table->timestampTz('created_at', 0)->nullable();
            $table->timestampTz('updated_at', 0)->nullable();
            $table->timestampTz('history_read_at', 0)->nullable();

            $table->unique('isin', 'ext_financial_instruments_isin_unique');
            $table->unique(['market', 'symbol'], 'ext_financial_instruments_market_symbol_unique');
            $table->unique(['programme', 'issue_code'], 'ext_financial_instruments_programme_issue_code_unique');
            $table->index(['kind', 'status'], 'ext_financial_instruments_kind_status_index');
            $table->index('maturity_date', 'ext_financial_instruments_maturity_date_index');
            $table->index('terms_document_id', 'ext_financial_instruments_terms_document_id_index');
            $table->index(['status', 'name', 'id'], 'financial_instruments_by_name');
            $table->foreign('terms_document_id', 'ext_financial_instruments_terms_document_id_foreign')->references('id')->on('ext_source_documents');
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('CREATE INDEX ext_financial_instruments_name_trgm ON ext_financial_instruments USING gin (kern_unaccent(lower((name)::text)) gin_trgm_ops)');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_financial_instruments');
    }
};
