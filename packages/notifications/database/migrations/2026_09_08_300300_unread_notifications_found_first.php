<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The bell asks, every time it polls, for a person's newest unread notifications. Through the index on
 * the person alone it read every notification they ever had, read ones included, and sorted them. This
 * one holds the unread only, newest last, so the bell reads its twenty from the end.
 *
 * Partial, which Postgres and SQLite both write the same way.
 */
return new class () extends Migration {
    private const string INDEX = 'notifications_unread_index';

    public function up(): void
    {
        DB::statement('CREATE INDEX ' . self::INDEX . ' ON notifications (notifiable_type, notifiable_id, created_at) WHERE read_at IS NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS ' . self::INDEX);
    }
};
