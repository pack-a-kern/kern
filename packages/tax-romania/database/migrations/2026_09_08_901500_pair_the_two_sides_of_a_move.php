<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Money moved between two of a taxpayer's own accounts is two rows — out of one, into the other — and
 * each names the other here ({@see \Kern\TaxRomania\Wallet\Actions\MoveMoney}).
 *
 * `cascadeOnDelete` both ways: half a move is money that left without arriving, or arrived from nowhere,
 * and every way a row can go — deleted from the list, merged as a duplicate, its account removed — takes
 * its other half with it, the ones that never pass through `DeleteFinancialTransaction` included.
 */
return new class () extends Migration {
    public function up(): void
    {
        Schema::table('financial_transactions', static function (Blueprint $table): void {
            $table->uuid('paired_transaction_id')->nullable();
            $table->index('paired_transaction_id', 'financial_transactions_paired_transaction_id_index');
            $table->foreign('paired_transaction_id', 'financial_transactions_paired_transaction_id_foreign')
                ->references('id')
                ->on('financial_transactions')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('financial_transactions', static function (Blueprint $table): void {
            $table->dropForeign('financial_transactions_paired_transaction_id_foreign');
            $table->dropIndex('financial_transactions_paired_transaction_id_index');
            $table->dropColumn('paired_transaction_id');
        });
    }
};
