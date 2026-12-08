<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * `tax_rule_sources` (`BLUEPRINT.md` §6.8) — skeleton only, links a `tax_rule_versions` row to the
 * `source_sections` row(s) that justify it, tagged with a `relation`
 * (`Kern\Legislation\Enums\SourceRelation`: `PRIMARY|AMENDMENT|GUIDANCE|EXAMPLE`).
 *
 * `BLUEPRINT.md`'s own listing gives this table only `rule_version_id`/`source_section_id`/
 * `relation`, with no explicit `id`; an `id` UUID primary key is added here to match this
 * codebase's own "every table has a UUID primary key" convention
 * (`docs/AGENTS.md` §6, `Kern\Platform\Crypto\Concerns\HasUuidPrimaryKey`), not a deviation from the
 * blueprint's actual columns.
 *
 * `source_section_id` is NOT NULL for the same reason as `fiscal_parameter_versions.source_section_id`
 * — this table's entire purpose is recording a rule's source backing (`docs/AGENTS.md` rule 3).
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('tax_rule_sources', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('rule_version_id');
            $table->uuid('source_section_id');
            $table->string('relation');
            $table->timestampTz('created_at', 0)->nullable();
            $table->timestampTz('updated_at', 0)->nullable();

            $table->unique(['rule_version_id', 'source_section_id', 'relation'], 'tax_rule_sources_unique');
            $table->foreign('rule_version_id', 'tax_rule_sources_rule_version_id_foreign')->references('id')->on('tax_rule_versions');
            $table->foreign('source_section_id', 'tax_rule_sources_source_section_id_foreign')->references('id')->on('ext_source_sections');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tax_rule_sources');
    }
};
