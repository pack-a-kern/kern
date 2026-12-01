<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `ext_company_financials` — a company's yearly accounts as the Ministry of Finance publishes them (ADR
 * 0032): one row per company per financial year, the headline figures of the balance sheet and the profit
 * and loss. Keyed by (cui, fiscal_year); global, owned by no tenant, like the rest of the record.
 *
 * Figures are whole lei, as the Ministry reports them — these filings carry no sub-unit — and are signed:
 * equity and the net result can be negative. A figure the filing left blank is null, not zero. `caen_code`
 * is the activity the company declared on that year's filing, kept beside the figures it belongs to.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::create('ext_company_financials', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('cui', 16);
            $table->unsignedSmallInteger('fiscal_year');
            $table->string('caen_code', 8)->nullable();

            // Balance sheet
            $table->bigInteger('fixed_assets_lei')->nullable();
            $table->bigInteger('current_assets_lei')->nullable();
            $table->bigInteger('liabilities_lei')->nullable();
            $table->bigInteger('equity_lei')->nullable();

            // Profit and loss
            $table->bigInteger('turnover_lei')->nullable();
            $table->bigInteger('total_revenue_lei')->nullable();
            $table->bigInteger('total_expenses_lei')->nullable();
            $table->bigInteger('gross_profit_lei')->nullable();
            $table->bigInteger('net_profit_lei')->nullable();
            $table->bigInteger('net_loss_lei')->nullable();
            $table->unsignedInteger('employees')->nullable();

            $table->string('source', 32);
            $table->string('raw_object_key', 255)->nullable();
            $table->timestampsTz();

            $table->unique(['cui', 'fiscal_year']);
            // The latest year for a company, and all companies of a year — each read off the index.
            $table->index(['cui', 'fiscal_year']);
            $table->index('fiscal_year');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ext_company_financials');
    }
};
