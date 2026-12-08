<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * `financial_transactions` (`BLUEPRINT.md` §6.3). Encrypted per §4.3: description, counterparty,
 * external id ("raw transaction description unde conține PII", "contrapărți identificabile").
 * `external_id_blind_index` supports exact lookup for idempotent re-entry of the same real-world
 * transaction, unique per `(account_id, external_id_blind_index)` — not global, mirroring
 * `financial_accounts.iban_blind_index`'s reasoning: an external id is only meaningful as "unique
 * within its own source system/account", never across the whole table.
 *
 * `import_batch_id` is carried in the schema (blueprint literal column) even though this
 * milestone builds no importer (`BLUEPRINT.md` §34 non-goal) — a future importer's tables would
 * otherwise force a migration onto every existing row; nothing in this task's code ever sets it.
 *
 * **No `updated_at` column** — the blueprint's literal column list for this table names only
 * `created_at`. A financial transaction, once recorded, is treated as an immutable ledger entry
 * for this milestone (no update/void action is built); `Kern\TaxRomania\Wallet\Models\
 * FinancialTransaction::UPDATED_AT = null` matches this at the model layer.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('financial_transactions', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tax_subject_id');
            $table->uuid('account_id');
            $table->date('booked_at');
            $table->bigInteger('amount_minor');
            $table->char('currency_code', 3);
            $table->text('description_ciphertext');
            $table->text('counterparty_ciphertext');
            $table->text('external_id_ciphertext')->nullable();
            $table->char('external_id_blind_index', 64)->nullable();
            $table->string('classification_status')->default('UNCLASSIFIED');
            $table->string('source')->default('MANUAL');
            $table->timestampTz('created_at', 0)->useCurrent();

            // "Which transactions came from this document" is the question the review screen asks
            // to know whether it has already been turned into one.
            $table->uuid('document_id')->nullable();
            $table->uuid('document_extraction_id')->nullable();
            $table->timestampTz('duplicate_reviewed_at', 0)->nullable();
            $table->uuid('bank_id')->nullable();
            $table->char('counterparty_blind_index', 64)->nullable();

            // Which import created this row. `nullOnDelete`: deleting the import record must never
            // take the transactions with it — undoing an import is an explicit act, not a side effect.
            $table->uuid('import_id')->nullable();

            $table->unique(['account_id', 'external_id_blind_index'], 'financial_transactions_dedupe_unique');
            $table->index(['account_id', 'booked_at'], 'financial_transactions_account_id_booked_at_index');
            $table->index('bank_id', 'financial_transactions_bank_id_index');
            $table->index('document_id', 'financial_transactions_document_id_index');
            $table->index('import_id', 'financial_transactions_import_id_index');
            $table->index(['tax_subject_id', 'booked_at'], 'financial_transactions_tax_subject_id_booked_at_index');
            $table->index(['tax_subject_id', 'counterparty_blind_index'], 'ft_subject_counterparty_index');
            $table->foreign('account_id', 'financial_transactions_account_id_foreign')->references('id')->on('financial_accounts')->cascadeOnDelete();
            $table->foreign('bank_id', 'financial_transactions_bank_id_foreign')->references('id')->on('ext_banks')->restrictOnDelete();
            $table->foreign('document_extraction_id', 'financial_transactions_document_extraction_id_foreign')->references('id')->on('document_extractions')->nullOnDelete();
            $table->foreign('document_id', 'financial_transactions_document_id_foreign')->references('id')->on('documents')->nullOnDelete();
            $table->foreign('import_id', 'financial_transactions_import_id_foreign')->references('id')->on('statement_imports')->nullOnDelete();
            $table->foreign('tax_subject_id', 'financial_transactions_tax_subject_id_foreign')->references('id')->on('tax_subjects')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financial_transactions');
    }
};
