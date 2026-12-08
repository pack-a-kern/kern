<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * Tags: what a transaction was *for*, beside what it was *taxed as*.
 *
 * ## Why not another category
 *
 * `transaction_splits.category_code` answers a tax question and comes from a closed vocabulary
 * (`config/tax_categories.php`) the tax engine will read. "Restaurants" and "Fuel" answer a
 * different question — the person's own, for filtering and monthly reports — and every one of them
 * is `EXPENSE` as far as a return is concerned. Mixing the two would put invented codes in front of
 * the engine, which `docs/AGENTS.md` rule 3 forbids.
 *
 * ## Why the name is encrypted
 *
 * Most tags are as dull as "groceries", and then one is "doctor Ion" or the name of a person being
 * lent money. A tag is free text a person writes about their own money, which is the same category
 * of data as the description beside it, and it is stored the same way.
 *
 * Filtering never decrypts: a screen filters by `tag_id`. `name_blind_index` exists for the one
 * lookup that has to happen by name — "is there already a tag called this?" — so an import
 * proposing "groceries" reuses the tag rather than creating a second one.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('transaction_tags', static function (Blueprint $table): void {
            $table->uuid('transaction_id');
            $table->uuid('tag_id');

            // Carried on the link as well, so the tenant scope applies to this table on its own
            // terms and a report can group by tag without joining back to the transaction.
            $table->uuid('tax_subject_id');
            $table->primary(['transaction_id', 'tag_id']);

            $table->index(['tax_subject_id', 'tag_id'], 'transaction_tags_tax_subject_id_tag_id_index');
            $table->foreign('tag_id', 'transaction_tags_tag_id_foreign')->references('id')->on('tags')->cascadeOnDelete();
            $table->foreign('tax_subject_id', 'transaction_tags_tax_subject_id_foreign')->references('id')->on('tax_subjects')->cascadeOnDelete();
            $table->foreign('transaction_id', 'transaction_tags_transaction_id_foreign')->references('id')->on('financial_transactions')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transaction_tags');
    }
};
