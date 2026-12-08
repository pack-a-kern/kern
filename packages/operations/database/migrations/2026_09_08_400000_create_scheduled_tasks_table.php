<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * Whether each schedulable task is currently active — the one thing about the schedule an
 * administrator may change at runtime.
 *
 * The schedule itself stays in `bootstrap/app.php`: *which* tasks exist is
 * what the packages declare as `Kern\Operations\Tasks\OperationTask` (code, reviewable, allowlisted) and
 * *when* they run is each package's config (env-overridable). Only the on/off switch is data, and this table is
 * a row per switch.
 *
 * That split is the whole design. A table that named the command to execute would be remote code
 * execution behind an administration form; a column holding a free-text cron expression is how a
 * job stops running forever with no error raised anywhere. Neither exists here.
 *
 * A missing row means "enabled": `Kern\Operations\Services\ScheduledTaskRegistry` treats
 * absence as the code-declared default, so declaring a task does not require a data
 * migration before it will run.
 *
 * `key` is the primary key rather than a generated id, matching `settings.key`: the value is a
 * closed enum case, not free-form input, and is the stable row identity.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('scheduled_tasks', static function (Blueprint $table): void {
            $table->string('key', 64)->primary();
            $table->boolean('enabled');
            $table->uuid('updated_by')->nullable();
            $table->timestampTz('created_at', 6)->nullable();
            $table->timestampTz('updated_at', 6)->nullable();

            $table->foreign('updated_by', 'scheduled_tasks_updated_by_foreign')->references('id')->on('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('scheduled_tasks');
    }
};
