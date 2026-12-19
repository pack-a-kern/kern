<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * The payouts a move took, found inside their taxpayer's rows. The ledger asks for them on every page it
 * lists (`WalletQuery::movesSaidByTheirPayouts()`); through the index on `moved_by_transaction_id` alone it
 * read every taxpayer's moved payouts and kept its own. Led by the taxpayer, and holding only the rows a
 * move took — the few there are — it reads theirs alone.
 *
 * Partial, which Postgres and SQLite both write the same way; the index on the column alone stays, for the
 * foreign key that clears a mark when its move is deleted.
 */
return new class () extends Migration {
    private const string INDEX = 'financial_transactions_subject_moved_by_index';

    public function up(): void
    {
        DB::statement('CREATE INDEX ' . self::INDEX . ' ON financial_transactions (tax_subject_id, moved_by_transaction_id) WHERE moved_by_transaction_id IS NOT NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS ' . self::INDEX);
    }
};
