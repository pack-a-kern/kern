<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Wallet\Queries;

use Kern\Investments\Contracts\MarketData;
use Kern\TaxRomania\Wallet\Models\FinancialAccount;
use Kern\TaxRomania\Wallet\Models\FinancialTransaction;
use Kern\TaxRomania\Wallet\Models\InvestmentLot;
use Kern\TaxRomania\Wallet\Models\InvestmentLotPayout;
use Kern\TaxRomania\Wallet\Models\TransactionSplit;

/**
 * Where each of a year's counted amounts came from: who paid it, into which account, and — for a coupon or a
 * dividend recorded against a holding — which bond or share paid it.
 *
 * The tax engine knows an amount only by the split it was built from (`BuildTaxFactsFromLedger`), and may not
 * read the ledger (ADR 0001), so a screen asking "what is this 96,029 made of" comes here with those split ids.
 *
 * Three queries a batch — the splits, their transactions, their accounts — all inside the active taxpayer's
 * scope, so an id from another ledger finds nothing rather than somebody else's payer. The payer and the account
 * name are encrypted and decrypted here, for the taxpayer the request is already scoped to.
 *
 * A broker's statement line often names no payer, so the holding the payout was posted to stands in: its
 * instrument rides along on the transactions query as a column (payout → lot, this package's own tables), and
 * the names come once, for every batch together, through the investments module's `MarketData` contract —
 * the only way this package may read an instrument (`InvestmentLot`).
 */
final readonly class IncomeSources
{
    public function __construct(private MarketData $market)
    {
    }

    /**
     * Ids asked for per query. A year of dividends or crypto can run to thousands of payments, and one `IN` list
     * of all of them meets the database's limit on bound parameters before it meets anything else.
     */
    public const int BATCH = 1000;

    /**
     * @param list<string> $splitIds
     *
     * @return array<string, array{payer: string|null, instrument: string|null, account_id: string, account_name: string, account_kind: string}>
     *         keyed by split id; a split no longer in the ledger is absent
     */
    public function of(array $splitIds): array
    {
        $sources = [];

        foreach (array_chunk($splitIds, self::BATCH) as $batch) {
            $sources += $this->batch($batch);
        }

        $instrumentIds = array_values(array_unique(array_filter(array_column($sources, 'instrument_id'))));
        $instruments = $instrumentIds === [] ? [] : $this->market->instruments($instrumentIds);

        return array_map(static fn (array $source): array => [
            'payer' => $source['payer'],
            'instrument' => $source['instrument_id'] === null ? null : ($instruments[$source['instrument_id']]->name ?? null),
            'account_id' => $source['account_id'],
            'account_name' => $source['account_name'],
            'account_kind' => $source['account_kind'],
        ], $sources);
    }

    /**
     * @param list<string> $splitIds
     *
     * @return array<string, array{payer: string|null, instrument_id: string|null, account_id: string, account_name: string, account_kind: string}>
     */
    private function batch(array $splitIds): array
    {
        /** @var array<string, string> $transactionOf */
        $transactionOf = TransactionSplit::query()
            ->whereKey($splitIds)
            ->pluck('transaction_id', 'id')
            ->all();

        $table = (new FinancialTransaction())->getTable();
        $payouts = (new InvestmentLotPayout())->getTable();
        $lots = (new InvestmentLot())->getTable();

        /** @var array<string, FinancialTransaction> $transactions */
        $transactions = FinancialTransaction::query()
            ->whereKey(array_values(array_unique($transactionOf)))
            ->select(["{$table}.id", "{$table}.tax_subject_id", "{$table}.account_id", "{$table}.counterparty_ciphertext"])
            // The holding a payout was posted to, as a column of this same query. One payment pays one
            // instrument; `limit 1` only keeps the column a single value.
            ->addSelect(['instrument_id' => InvestmentLotPayout::query()
                ->join($lots, "{$lots}.id", '=', "{$payouts}.lot_id")
                ->whereColumn("{$payouts}.transaction_id", "{$table}.id")
                ->whereColumn("{$lots}.tax_subject_id", "{$table}.tax_subject_id")
                ->select("{$lots}.instrument_id")
                ->orderBy("{$payouts}.id")
                ->limit(1)])
            ->get()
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
                'instrument_id' => is_string($transaction->getAttribute('instrument_id')) ? $transaction->getAttribute('instrument_id') : null,
                'account_id' => $transaction->account_id,
                'account_name' => $account->display_name_ciphertext,
                'account_kind' => $account->kind->value,
            ];
        }

        return $sources;
    }
}
