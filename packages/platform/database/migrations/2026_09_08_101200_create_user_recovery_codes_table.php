<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * `user_recovery_codes` (`BLUEPRINT.md` §6.1) — single-use MFA fallback codes.
 *
 * `code_hash` is a one-way hash (`Illuminate\Support\Facades\Hash`, Argon2id — the same driver
 * `password_hash` uses, `BLUEPRINT.md` §4.7), **not** `Kern\Platform\Crypto\Casts\Encrypted`: a
 * recovery code only ever needs to be *verified*, never redisplayed, and a one-way hash is a
 * strictly stronger guarantee than reversible encryption for a value that must never be recovered
 * even by the application itself — encrypting it as well would add nothing (`docs/CODE-QUALITY.md`
 * §4, no pointless abstraction/mechanism layering).
 *
 * `used_at` is the single-use enforcement: `Kern\Platform\Identity\Actions\RedeemRecoveryCode`
 * matches the submitted code against every `used_at IS NULL` row for the user (there are only
 * ever a handful, per `config('identity.recovery_codes.count')`), and a replay of an already-used
 * code always fails because its row is excluded from that query — see that class's own tests for
 * the single-use regression proof.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('user_recovery_codes', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->string('code_hash');
            $table->timestampTz('used_at', 0)->nullable();
            $table->timestampTz('created_at', 0);

            $table->index(['user_id', 'used_at'], 'user_recovery_codes_user_id_used_at_index');
            $table->foreign('user_id', 'user_recovery_codes_user_id_foreign')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_recovery_codes');
    }
};
