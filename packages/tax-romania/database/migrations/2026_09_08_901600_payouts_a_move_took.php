<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The payouts a move took on: each names the move's outgoing half, so the list can show them as moved.
 * Deleting the move clears the mark — the payout is there still, its money no longer moved.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('financial_transactions', static function (Blueprint $table): void {
            $table->uuid('moved_by_transaction_id')->nullable();
            $table->index('moved_by_transaction_id', 'financial_transactions_moved_by_transaction_id_index');
            $table->foreign('moved_by_transaction_id', 'financial_transactions_moved_by_transaction_id_foreign')
                ->references('id')
                ->on('financial_transactions')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('financial_transactions', static function (Blueprint $table): void {
            $table->dropForeign('financial_transactions_moved_by_transaction_id_foreign');
            $table->dropIndex('financial_transactions_moved_by_transaction_id_index');
            $table->dropColumn('moved_by_transaction_id');
        });
    }
};
