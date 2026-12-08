<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * Which maturity reminders have gone out: one row per deposit and per distance from its maturity
 * (`wallet.deposit.reminder_days`). The unique pair is what makes "7 days before" a thing sent once,
 * however often the daily task runs or is retried.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('deposit_maturity_reminders', static function (Blueprint $table): void {
            $table->uuid('account_id');
            $table->uuid('tax_subject_id');
            $table->smallInteger('days_before');
            $table->timestampTz('sent_at', 0);
            $table->primary(['account_id', 'days_before']);

            $table->index('tax_subject_id', 'deposit_maturity_reminders_tax_subject_id_index');
            $table->foreign('account_id', 'deposit_maturity_reminders_account_id_foreign')->references('account_id')->on('deposit_terms')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deposit_maturity_reminders');
    }
};
