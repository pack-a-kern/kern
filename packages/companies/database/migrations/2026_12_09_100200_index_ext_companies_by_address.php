<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The companies at one address — the same place and the same register address text — read off an index instead
 * of the whole register. It leads with the place, so it also serves every lookup the place's own index did, and
 * that one goes.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('ext_companies', static function (Blueprint $table): void {
            $table->index(['place_name_id', 'address'], 'ext_companies_by_address');
            $table->dropIndex(['place_name_id']);
        });
    }

    public function down(): void
    {
        Schema::table('ext_companies', static function (Blueprint $table): void {
            $table->index('place_name_id');
            $table->dropIndex('ext_companies_by_address');
        });
    }
};
