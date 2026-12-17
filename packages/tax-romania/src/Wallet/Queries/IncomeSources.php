<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Wallet\Queries;

use Kern\TaxRomania\Wallet\Models\FinancialAccount;
use Kern\TaxRomania\Wallet\Models\FinancialTransaction;
use Kern\TaxRomania\Wallet\Models\TransactionSplit;

/**
 * Where each of a year's counted amounts came from: who paid it and into which account.
 *
 * The tax engine knows an amount only by the split it was built from (`BuildTaxFactsFromLedger`), and may not
 * read the ledger (ADR 0001), so a screen asking "what is this 96,029 made of" comes here with those split ids.
 *
 * Three queries a batch — the splits, their transactions, their accounts — all inside the active taxpayer's
 * scope, so an id from another ledger finds nothing rather than somebody else's payer. The payer and the account
 * name are encrypted and decrypted here, for the taxpayer the request is already scoped to.
 */
final class IncomeSources
{
    /**
     * Ids asked for per query. A year of dividends or crypto can run to thousands of payments, and one `IN` list
     * of all of them meets the database's limit on bound parameters before it meets anything else.
     */
    public const int BATCH = 1000;

    /**
     * @param list<string> $splitIds
     *
     * @return array<string, array{payer: string|null, account_id: string, account_name: string, account_kind: string}>
     *         keyed by split id; a split no longer in the ledger is absent
     */
    public function of(array $splitIds): array
    {
        $sources = [];

        foreach (array_chunk($splitIds, self::BATCH) as $batch) {
            $sources += $this->batch($batch);
        }

        return $sources;
    }

    /**
     * @param list<string> $splitIds
     *
     * @return array<string, array{payer: string|null, account_id: string, account_name: string, account_kind: string}>
     */
    private function batch(array $splitIds): array
    {
        /** @var array<string, string> $transactionOf */
        $transactionOf = TransactionSplit::query()
            ->whereKey($splitIds)
            ->pluck('transaction_id', 'id')
            ->all();

        /** @var array<string, FinancialTransaction> $transactions */
        $transactions = FinancialTransaction::query()
            ->whereKey(array_values(array_unique($transactionOf)))
            ->get(['id', 'tax_subject_id', 'account_id', 'counterparty_ciphertext'])
            ->keyBy('id')
            ->all();

        /** @var array<string, FinancialAccount> $accounts */
        $accounts = FinancialAccount::query()
            ->whereKey(array_values(array_unique(array_map(
                static fn (FinancialTransaction $transaction): string => $transaction->account_id,
                $transactions,
            ))))
            ->get(['id', 'tax_subject_id', 'kind', 'display_name_ciphertext'])
            ->keyBy('id')
            ->all();

        $sources = [];

        foreach ($transactionOf as $splitId => $transactionId) {
            $transaction = $transactions[$transactionId] ?? null;
            $account = $transaction === null ? null : ($accounts[$transaction->account_id] ?? null);

            if ($transaction === null || $account === null) {
                continue;
            }

            $payer = trim($transaction->counterparty_ciphertext);

            $sources[$splitId] = [
                'payer' => $payer === '' ? null : $payer,
                'account_id' => $transaction->account_id,
                'account_name' => $account->display_name_ciphertext,
                'account_kind' => $account->kind->value,
            ];
        }

        return $sources;
    }
}
