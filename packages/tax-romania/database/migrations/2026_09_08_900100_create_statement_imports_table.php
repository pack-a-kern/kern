<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * One bank statement, on its way from a file to transactions.
 *
 * ## Why an import is a record rather than a request
 *
 * Reading a statement is not one action. A person uploads a file, confirms which column is which,
 * looks through a few hundred proposed rows, and only then saves — with a queue job doing the
 * saving. Every one of those steps can be left and come back to, and the last one has to be
 * undoable, because "I imported the wrong month" is the mistake this feature invites.
 *
 * So the import is a row with a state, and the transactions it created point back at it.
 *
 * ## The mapping is kept, but never reused
 *
 * `column_mapping` records how *this* file was read: which column was the date, what the decimal
 * separator was, the format of the dates. It is provenance — "why did that row become 1.234,56 RON
 * on 5 March" — and deliberately not a template for the next file. Matching columns is cheap, the
 * model does it per file, and a remembered mapping applied to a slightly changed export is how an
 * amount column silently becomes a balance column.
 *
 * The file itself is a document (`document_id`), stored and encrypted like every other, so the
 * evidence for an imported figure is the statement it came from.
 */
return new class () extends Migration {
    public function up(): void
    {
        if (MergedMigrations::ranBefore(__FILE__)) {
            return;
        }

        Schema::create('statement_imports', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('tax_subject_id');

            // Where the rows will land, and which bank they came from.
            $table->uuid('account_id');
            $table->uuid('bank_id')->nullable();

            // The uploaded file. `nullOnDelete`, so deleting the statement afterwards loses the
            // evidence but never the record of what was imported — or the ability to undo it.
            $table->uuid('document_id')->nullable();

            // `Kern\TaxRomania\StatementImport\Enums\StatementFormat` — CSV, XLSX, XLS, PDF.
            $table->string('format')->nullable();
            $table->string('sheet')->nullable();

            // `Kern\TaxRomania\StatementImport\Enums\StatementImportStatus`.
            $table->string('status');

            // A closed code, never a provider response or a line of the file.
            $table->string('failure_reason')->nullable();
            $table->text('preview_ciphertext')->nullable();

            // How this file was read, and who decided it: `AI` or `PERSON`.
            $table->jsonb('column_mapping')->nullable();
            $table->string('mapping_source')->nullable();

            // What the review screen and the history page count.
            $table->integer('row_count')->default(0);
            $table->integer('duplicate_count')->default(0);
            $table->integer('excluded_count')->default(0);
            $table->integer('imported_count')->default(0);
            $table->uuid('created_by')->nullable();
            $table->timestampTz('imported_at', 0)->nullable();
            $table->timestampTz('created_at', 0)->nullable();
            $table->timestampTz('updated_at', 0)->nullable();

            // Zero for imports made before the counts existed. The screen hides the line rather
            // than claiming a statement with no lines in it.
            $table->integer('lines_read')->default(0);
            $table->integer('lines_folded')->default(0);
            $table->integer('lines_skipped')->default(0);
            $table->string('ai_failure_reason')->nullable();

            $table->index(['tax_subject_id', 'created_at'], 'statement_imports_tax_subject_id_created_at_index');
            $table->foreign('account_id', 'statement_imports_account_id_foreign')->references('id')->on('financial_accounts')->restrictOnDelete();
            $table->foreign('bank_id', 'statement_imports_bank_id_foreign')->references('id')->on('ext_banks')->restrictOnDelete();
            $table->foreign('document_id', 'statement_imports_document_id_foreign')->references('id')->on('documents')->nullOnDelete();
            $table->foreign('tax_subject_id', 'statement_imports_tax_subject_id_foreign')->references('id')->on('tax_subjects')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('statement_imports');
    }
};
