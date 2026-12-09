<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each company's standing, stored (`active`, `radiated`… — CompanyStatus): worked out from ONRC's states and
 * ANAF's word ({@see \Kern\Companies\Sources\Onrc\CompanyStanding}) and written after each import and ANAF check
 * ({@see \Kern\Companies\Ingestion\CompanyStandings}), so a page, a filter and a count read one indexed column.
 * Null until first written: `companies:refresh-standings` fills a register imported before this column.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('ext_companies', static function (Blueprint $table): void {
            $table->string('status', 12)->nullable();
            $table->index('status', 'ext_companies_by_status');
        });
    }

    public function down(): void
    {
        Schema::table('ext_companies', static function (Blueprint $table): void {
            $table->dropIndex('ext_companies_by_status');
            $table->dropColumn('status');
        });
    }
};
