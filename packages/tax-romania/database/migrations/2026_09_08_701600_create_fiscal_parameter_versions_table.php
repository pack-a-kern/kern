<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * `fiscal_parameter_versions` (`BLUEPRINT.md` §6.8) — skeleton only, see
 * `2026_09_08_701400_create_fiscal_parameters_table.php`'s docblock.
 *
 * `fiscal_parameter_id` renames `BLUEPRINT.md`'s literal `parameter_id` to match this codebase's own
 * `{referenced_table_singular}_id` convention (`official_source_id`, `source_document_id`, ...) —
 * a naming normalisation, not a schema deviation.
 *
 * `source_section_id` is **NOT NULL** — `BLUEPRINT.md` marks every other nullable column in this
 * document explicitly with the word "nullable"; this one is not, and `docs/AGENTS.md` rule 3
 * ("never introduce a tax rate, threshold, or ceiling without a `source_section_id`") makes that
 * the only correct reading. A fiscal parameter value with no source citation cannot exist as a
 * row, not merely "should not" by convention.
 *
 * `status` (`Kern\Platform\Approval\ApprovalStatus`) defaults to `CANDIDATE`.
 * **No application code path in this module can ever set `APPROVED`** —
 * `Kern\TaxRomania\FiscalParameters\Models\FiscalParameterVersion` uses the
 * `Kern\Platform\Approval\ForbidsAgentApproval` trait, which throws on `save()` if the
 * in-memory `status` is `APPROVED`, enforcing `docs/AGENTS.md` §9 / `BLUEPRINT.md` §9.3 in code, not
 * only by review. No DB-level `CHECK` constraint blocks the value itself (Laravel's schema builder
 * has inconsistent cross-driver `CHECK` support — same trade-off `docs/handoff/014-source-registry-bnr.md`
 * documented as an open question) — the guard is application-level and tested
 * (`tests/Unit/Domain/TaxKnowledge/ForbidsAgentApprovalTest.php`).
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('fiscal_parameter_versions', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('fiscal_parameter_id');
            $table->date('valid_from');
            $table->date('valid_until')->nullable();
            $table->json('value_json');
            $table->uuid('source_section_id');
            $table->string('status')->default('CANDIDATE');
            $table->uuid('approved_by')->nullable();
            $table->timestampTz('approved_at', 0)->nullable();
            $table->timestampTz('created_at', 0)->nullable();
            $table->timestampTz('updated_at', 0)->nullable();
            $table->jsonb('evidence')->nullable();

            $table->index(['fiscal_parameter_id', 'valid_from'], 'fiscal_parameter_versions_effective_lookup');
            $table->foreign('approved_by', 'fiscal_parameter_versions_approved_by_foreign')->references('id')->on('users');
            $table->foreign('fiscal_parameter_id', 'fiscal_parameter_versions_fiscal_parameter_id_foreign')->references('id')->on('fiscal_parameters');
            $table->foreign('source_section_id', 'fiscal_parameter_versions_source_section_id_foreign')->references('id')->on('ext_source_sections');
        });

        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE fiscal_parameter_versions ADD CONSTRAINT fiscal_parameter_versions_approved_by_a_person CHECK ((((status)::text <> \'APPROVED\'::text) OR ((approved_by IS NOT NULL) AND (approved_at IS NOT NULL))))');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('fiscal_parameter_versions');
    }
};
