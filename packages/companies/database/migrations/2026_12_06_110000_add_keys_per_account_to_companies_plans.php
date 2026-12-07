<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How many API keys an account on the plan may hold at once (ADR 0033 §6) — null, as for every other limit, is
 * none. Existing plans keep none, so no account loses a key it holds.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('companies_plans', static function (Blueprint $table): void {
            $table->unsignedInteger('keys_per_account')->nullable()->after('requests_per_day');
        });
    }

    public function down(): void
    {
        Schema::table('companies_plans', static function (Blueprint $table): void {
            $table->dropColumn('keys_per_account');
        });
    }
};
