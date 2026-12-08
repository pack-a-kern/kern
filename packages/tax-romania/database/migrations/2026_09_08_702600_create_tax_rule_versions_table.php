<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * `tax_rule_versions` (`BLUEPRINT.md` §6.8) — skeleton only, see
 * `2026_09_08_702500_create_tax_rules_table.php`'s docblock.
 *
 * Source backing for a rule version is `tax_rule_sources` (a rule version may cite several
 * sections with different relations — PRIMARY/AMENDMENT/GUIDANCE/EXAMPLE), not a single column
 * here — matching `BLUEPRINT.md` §6.8's own schema, which gives `tax_rule_versions` no
 * `source_section_id` column.
 *
 * `status` (`Kern\Platform\Approval\ApprovalStatus`) defaults to `CANDIDATE` and is
 * guarded identically to `fiscal_parameter_versions.status` — see that migration's docblock and
 * `Kern\Platform\Approval\ForbidsAgentApproval`.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('tax_rule_versions', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tax_rule_id');
            $table->string('semantic_version');
            $table->date('valid_from');
            $table->date('valid_until')->nullable();
            $table->string('implementation_class')->nullable();
            $table->json('config_json');
            $table->string('status')->default('CANDIDATE');
            $table->char('source_hash', 64)->nullable();
            $table->timestampTz('approved_at', 0)->nullable();
            $table->timestampTz('created_at', 0)->nullable();
            $table->timestampTz('updated_at', 0)->nullable();
            $table->uuid('approved_by')->nullable();

            $table->unique(['tax_rule_id', 'semantic_version'], 'tax_rule_versions_semver_unique');
            $table->index(['tax_rule_id', 'valid_from'], 'tax_rule_versions_effective_lookup');
            $table->foreign('tax_rule_id', 'tax_rule_versions_tax_rule_id_foreign')->references('id')->on('tax_rules');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_rule_versions');
    }
};
