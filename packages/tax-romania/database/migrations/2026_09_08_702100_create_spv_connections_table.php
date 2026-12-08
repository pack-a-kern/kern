<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * `spv_connections` (`BLUEPRINT.md` §6.11). One row per tax subject's link to ANAF's SPV, for either
 * documented auth route (`docs/reference/anaf-spv-integration.md`): the PF username/password/OTP
 * portal flow, or a qualified digital certificate.
 *
 * Deliberately **no** `password_ciphertext` column — `BLUEPRINT.md` §6.11 says so explicitly, and
 * §13.3/§34 rule out permanent SPV password storage entirely. `credential_policy` records that
 * this is a structural guarantee, not just an omission a future migration could quietly undo
 * (`Kern\TaxRomania\Spv\Enums\SpvCredentialPolicy` has exactly one case today for the same reason
 * `Kern\Platform\Identity\Enums\MfaMethodType` has exactly one).
 *
 * `username_ciphertext`/`username_blind_index` only apply to `USER_PASSWORD_OTP` connections — a
 * certificate holder authenticates by certificate, not by a stored username (`docs/reference/
 * anaf-spv-integration.md`: "the certificate holder gets access to every CIF/CNP they are
 * authorised for"). Both stay `null` for a `CERTIFICATE` connection.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('spv_connections', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tax_subject_id');
            $table->string('auth_method');
            $table->string('credential_policy');
            $table->text('username_ciphertext')->nullable();
            $table->string('username_blind_index')->nullable();
            $table->string('status');
            $table->timestampTz('last_success_at', 0)->nullable();
            $table->string('last_error_code')->nullable();
            $table->timestampTz('created_at', 0)->nullable();
            $table->timestampTz('updated_at', 0)->nullable();
            $table->text('last_error_message')->nullable();

            $table->unique(['tax_subject_id', 'username_blind_index'], 'spv_connections_tax_subject_id_username_blind_index_unique');
            $table->index('tax_subject_id', 'spv_connections_tax_subject_id_index');
            $table->foreign('tax_subject_id', 'spv_connections_tax_subject_id_foreign')->references('id')->on('tax_subjects')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('spv_connections');
    }
};
