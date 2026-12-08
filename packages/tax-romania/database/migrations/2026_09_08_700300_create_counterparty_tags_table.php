<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * What a person already decided about a counterparty, so they are not asked again every month.
 *
 * A statement is mostly the same names over and over: the employer, the landlord, the supermarket.
 * Answering them once and applying that answer to every later row is what keeps an import cheap —
 * the AI is then only asked about names nobody has seen before — and it is what makes the second
 * statement from a bank almost instant.
 *
 * ## Keyed by direction
 *
 * The same party can appear on both sides: money *to* a friend is a loan, money *from* them is its
 * repayment; money to a bank is a fee, money from it is interest. One rule per counterparty would
 * have to pick one of those and be wrong half the time.
 *
 * ## Who decided
 *
 * `source` separates an answer a person gave from one a model proposed and nobody corrected. A
 * person's rule is never overwritten by a proposal — the whole value of this table is that it holds
 * decisions, and a decision that a machine can quietly replace is not one.
 *
 * The counterparty itself is not stored here: the blind index is enough to find the rule, and a
 * second encrypted copy of a name already on every transaction would be one more place to leak it.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            // Constraint names an upgraded database kept from the table's old name; a new installation's (060).
            MergedMigrations::renameConstraints('counterparty_tags', [
                'counterparty_rule_tags_rule_id_not_null' => 'counterparty_tags_counterparty_id_not_null',
                'counterparty_rule_tags_tag_id_not_null' => 'counterparty_tags_tag_id_not_null',
                'counterparty_rule_tags_tax_subject_id_not_null' => 'counterparty_tags_tax_subject_id_not_null',
                'counterparty_rule_tags_pkey' => 'counterparty_tags_pkey',
                'counterparty_rule_tags_rule_id_foreign' => 'counterparty_tags_counterparty_id_foreign',
                'counterparty_rule_tags_tag_id_foreign' => 'counterparty_tags_tag_id_foreign',
                'counterparty_rule_tags_tax_subject_id_foreign' => 'counterparty_tags_tax_subject_id_foreign',
            ]);

            return;
        }

        Schema::create('counterparty_tags', static function (Blueprint $table): void {
            $table->uuid('counterparty_id');
            $table->uuid('tag_id');
            $table->uuid('tax_subject_id');
            $table->primary(['counterparty_id', 'tag_id']);

            $table->foreign('counterparty_id', 'counterparty_tags_counterparty_id_foreign')->references('id')->on('counterparty_rules')->cascadeOnDelete();
            $table->foreign('tag_id', 'counterparty_tags_tag_id_foreign')->references('id')->on('tags')->cascadeOnDelete();
            $table->foreign('tax_subject_id', 'counterparty_tags_tax_subject_id_foreign')->references('id')->on('tax_subjects')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('counterparty_tags');
    }
};
