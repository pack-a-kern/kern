<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * Spatie's roles and permissions tables, written out explicitly rather than published from the
 * package's config-driven stub.
 *
 * Two reasons. The stub reads every table and column name from `config/permission.php` at
 * migration time, so the schema this project actually has is not readable from this file — and a
 * later config edit would silently describe tables that do not match. And it declares `model_id`
 * as `unsignedBigInteger`, while `users.id` is a UUIDv7 (`BLUEPRINT.md` §4.2, assigned in the
 * model constructor so it is available as encryption AAD): a role assignment would have inserted
 * 0 and every permission check would have answered "no" while looking like a correct denial.
 *
 * Teams are not used, so the team columns and their composite keys are omitted entirely.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('model_has_permissions', static function (Blueprint $table): void {
            $table->bigInteger('permission_id');
            $table->string('model_type');
            $table->uuid('model_id');
            $table->primary(['permission_id', 'model_id', 'model_type']);

            $table->index(['model_id', 'model_type'], 'model_has_permissions_model_id_model_type_index');
            $table->foreign('permission_id', 'model_has_permissions_permission_id_foreign')->references('id')->on('permissions')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('model_has_permissions');
    }
};
