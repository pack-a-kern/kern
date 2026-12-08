<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * `tax_assessment_lines` (`BLUEPRINT.md` §6.7) — one rule's output within a `tax_assessments` run.
 * Amounts are always RON minor units (the currency every rule computes in, per the §2.4 chain —
 * a `tax_facts` row in a foreign currency is converted to RON *before* a rule ever sees it, see
 * `Kern\TaxRomania\TaxEngine\Services\FxConversionPolicy`), so unlike `tax_facts` this table carries no
 * `currency_code` column.
 *
 * `legal_rule_version_id` is a real foreign key into `tax_rule_versions` (`Kern\Legislation`
 * — a cross-module database reference, not a cross-module *Eloquent model import*; see
 * `docs/adr/0010-tax-engine-ports-and-adapters.md` for how this module resolves that row without
 * ever importing a `TaxKnowledge` Eloquent model itself — `Kern\TaxRomania\FiscalParameters\Providers\
 * EloquentTaxRuleVersionProvider` does that on TaxEngine's behalf, behind the
 * `TaxRuleVersionProvider` port). This is exactly `BLUEPRINT.md` §30's chain made queryable:
 * `tax_assessment_lines` →
 * `legal_rule_version_id` → `tax_rule_versions` → `tax_rule_sources` → `source_sections` →
 * `source_document_versions`.
 *
 * **`calculation_trace_json` is beyond the literal schema, added deliberately.** With
 * `tax_assessments.calculation_trace_object_path` left unpopulated this milestone (see that
 * migration's docblock), this is the only persisted form of
 * `Kern\TaxRomania\TaxEngine\DataTransferObjects\CalculationTrace` — the entire reason this module
 * exists (`BLUEPRINT.md` §38-F, §39). Storing it per-line (not only returning it to an in-memory
 * caller) means "why is my CASS X" is answerable by reading a persisted row years later, not only
 * at the moment the assessment ran.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('tax_assessment_lines', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('assessment_id');
            $table->string('tax_code');
            $table->string('category_code');
            $table->bigInteger('taxable_base_minor');
            $table->string('rate_decimal')->nullable();
            $table->bigInteger('tax_minor');
            $table->uuid('legal_rule_version_id');
            $table->string('explanation_key');
            $table->json('calculation_trace_json');
            $table->timestampTz('created_at', 0);

            $table->index(['assessment_id', 'tax_code'], 'tax_assessment_lines_assessment_tax_code');
            $table->foreign('assessment_id', 'tax_assessment_lines_assessment_id_foreign')->references('id')->on('tax_assessments');
            $table->foreign('legal_rule_version_id', 'tax_assessment_lines_legal_rule_version_id_foreign')->references('id')->on('tax_rule_versions');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_assessment_lines');
    }
};
