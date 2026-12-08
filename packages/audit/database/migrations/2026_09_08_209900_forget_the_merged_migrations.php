<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Kern\Platform\Database\MergedMigrations;

/**
 * The last of this package's merged migrations: on a database the old ones built, their names leave the
 * `migrations` table (`../merged-migrations.php`), which then lists only migrations that exist.
 */
return new class () extends Migration {
    public function up(): void
    {
        // Only with kern/platform installed: see `../merged-migrations.php`.
        if (class_exists(MergedMigrations::class)) {
            MergedMigrations::forget(__FILE__);
        }
    }

    public function down(): void
    {
    }
};
