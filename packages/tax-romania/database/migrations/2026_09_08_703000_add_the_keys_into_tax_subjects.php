<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * The audit trail's keys into `tax_subjects`, added by the package that owns `tax_subjects` (ADR 0034): the audit
 * tables are the core's, made before any workspace's, and a core table never depends on a workspace's migrations.
 * RESTRICT: a taxpayer named in the trail is not deleted; purging TaxOS drops these keys and keeps the rows.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::table('audit_chain_heads', static function (Blueprint $table): void {
            $table->foreign('subject_id', 'audit_chain_heads_subject_id_foreign')->references('id')->on('tax_subjects')->restrictOnDelete();
        });
        Schema::table('audit_events', static function (Blueprint $table): void {
            $table->foreign('subject_id', 'audit_events_subject_id_foreign')->references('id')->on('tax_subjects')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('audit_chain_heads', static function (Blueprint $table): void {
            $table->dropForeign('audit_chain_heads_subject_id_foreign');
        });
        Schema::table('audit_events', static function (Blueprint $table): void {
            $table->dropForeign('audit_events_subject_id_foreign');
        });
    }
};
