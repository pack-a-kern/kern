<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Wallet\Actions;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Kern\TaxRomania\TaxEngine\Services\FinalYearGuard;
use Kern\TaxRomania\Wallet\Enums\AccountKind;
use Kern\TaxRomania\Wallet\Enums\RecordSource;
use Kern\TaxRomania\Wallet\Enums\TransactionClassificationStatus;
use Kern\TaxRomania\Wallet\Enums\WalletAuditEvent;
use Kern\TaxRomania\Wallet\Exceptions\MoveExceedsBalanceException;
use Kern\TaxRomania\Wallet\Exceptions\MoveNotPossibleException;
use Kern\TaxRomania\Wallet\Models\FinancialAccount;
use Kern\TaxRomania\Wallet\Models\FinancialTransaction;
use Kern\TaxRomania\Wallet\Models\TransactionSplit;
use Kern\TaxRomania\Wallet\Services\AccountBalances;
use Kern\TaxRomania\Wallet\Services\DepositMovements;
use Kern\TaxRomania\Wallet\Services\WalletAudit;

/**
 * Money a person took out of an investments account into one of their own — dividends, coupons, a sale's
 * proceeds, withdrawn from the broker to the bank.
 *
 * An investments account takes no typed transaction: its money is computed from the holdings. Without
 * this, money withdrawn from it stayed there on screen for ever, while the bank account it reached showed
 * it a second time once its statement was imported.
 *
 * ## Two rows, each naming the other
 *
 * Out of one account, into the other, both a `TRANSFER`, so the money is neither income nor spending: the
 * dividend was income once, when it was credited, and the reports drop every transfer
 * ({@see \Kern\TaxRomania\Wallet\Queries\WalletReports}). The overview nets transfers out against transfers
 * in, so the total stays as it was and only the two balances change. `paired_transaction_id` links them,
 * one to the other: deleting either deletes both, editing one alone is refused
 * ({@see \Kern\TaxRomania\Wallet\Exceptions\PartOfAMoveException}).
 *
 * Each row is described by the other account's name, as a deposit's movements are by the deposit's
 * ({@see DepositMovements::nameOf()}): a sentence stored in the ledger would be one language frozen into data.
 *
 * ## The payouts it took
 *
 * The rows the person ticked to move — a coupon, a dividend — are marked with the move's outgoing half
 * (`moved_by_transaction_id`), so the list shows them as moved on. Only money that came into this account
 * by the move's day, not itself half of a move and not moved already, is taken; anything else refuses the
 * whole move. The amount moved may be a round sum other than theirs: the list hides the outgoing half only
 * when the payouts it took come to exactly what it moved ({@see \Kern\TaxRomania\Wallet\Queries\WalletQuery}).
 * Deleting the move clears the marks.
 *
 * ## Never more than it holds
 *
 * A move takes its money out of every balance from its day on, so it is refused when the account would go
 * below nought on that day or any later one — the most that can go is its lowest balance from then on. The
 * account is locked while that is read and the rows are written, so two moves at once cannot both spend
 * the same money.
 */
final readonly class MoveMoney
{
    public function __construct(
        private WalletAudit $audit,
        private FinalYearGuard $finalYears,
    ) {
    }

    /**
     * @param  list<string>  $payoutIds  the rows the money came in by, marked as moved by this move
     * @return array{out: FinancialTransaction, in: FinancialTransaction}
     */
    public function __invoke(
        string $subjectId,
        string $fromAccountId,
        string $toAccountId,
        int $amountMinor,
        string $bookedAt,
        ?string $actorId = null,
        array $payoutIds = [],
    ): array {
        if ($amountMinor <= 0) {
            throw MoveNotPossibleException::because('A move takes a positive amount.');
        }

        if ($fromAccountId === $toAccountId) {
            throw MoveNotPossibleException::because('A move is between two accounts.');
        }

        // Both halves are on one day, so one year is asked about.
        $this->finalYears->assertYearIsOpen($subjectId, new DateTimeImmutable($bookedAt));

        return DB::transaction(function () use ($subjectId, $fromAccountId, $toAccountId, $amountMinor, $bookedAt, $actorId, $payoutIds): array {
            // Tenant-scoped: another subject's account is not found, and not found refuses.
            $from = FinancialAccount::query()->lockForUpdate()->findOrFail($fromAccountId);
            $to = FinancialAccount::query()->findOrFail($toAccountId);
            $currency = self::assertMovable($subjectId, $from, $to);

            $available = AccountBalances::lowestFrom($from->id, $currency, $bookedAt);

            if ($available < $amountMinor) {
                throw MoveExceedsBalanceException::fromThatDayOn();
            }

            // Read under the account's lock, which every move takes: two moves cannot both take one payout.
            $payouts = self::payouts($from->id, $payoutIds, $bookedAt);

            $out = self::half($subjectId, $from->id, $bookedAt, -$amountMinor, $currency, DepositMovements::nameOf($to));
            $in = self::half($subjectId, $to->id, $bookedAt, $amountMinor, $currency, DepositMovements::nameOf($from));

            $out->paired_transaction_id = $in->id;
            $out->save();
            $in->paired_transaction_id = $out->id;
            $in->save();

            // Every one checked is marked, or the move is undone with the transaction: a payout deleted
            // between the check and this — its row not locked — must not leave a move marked short.
            if ($payouts !== [] && FinancialTransaction::query()->whereKey($payouts)->whereNull('moved_by_transaction_id')
                ->update(['moved_by_transaction_id' => $out->id]) !== count($payouts)) {
                throw MoveNotPossibleException::because('A payout to move changed while it was being moved.');
            }

            $this->audit->record(
                subjectId: $subjectId,
                actorId: $actorId,
                eventType: WalletAuditEvent::MONEY_MOVED->value,
                resourceType: WalletAuditEvent::MONEY_MOVED->resourceType(),
                resourceId: $out->id,
                payload: [
                    // Ids, amount, currency and day — what a later question is about. The names are
                    // encrypted on the rows and stay out.
                    'from_account_id' => $from->id,
                    'to_account_id' => $to->id,
                    'in_transaction_id' => $in->id,
                    'amount_minor' => $amountMinor,
                    'currency_code' => $currency,
                    'booked_at' => $bookedAt,
                    // The payouts it took, by id: an audit entry holds single values.
                    ...($payouts === [] ? [] : ['payout_transaction_ids' => implode(',', $payouts)]),
                ],
            );

            return ['out' => $out, 'in' => $in];
        });
    }

    /**
     * The payouts a move takes, every one money that came into this account by the move's day and is free
     * to go: not half of a move, not moved already. Tenant-scoped, so another taxpayer's row is not found — and a row not
     * found, like any other that cannot be taken, refuses the move rather than being skipped.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    private static function payouts(string $accountId, array $ids, string $bookedAt): array
    {
        $ids = array_values(array_unique($ids));

        if ($ids === []) {
            return [];
        }

        $taken = FinancialTransaction::query()
            ->whereKey($ids)
            ->where('account_id', $accountId)
            ->where('amount_minor', '>', 0)
            ->whereDate('booked_at', '<=', $bookedAt)
            ->whereNull('paired_transaction_id')
            ->whereNull('moved_by_transaction_id')
            ->count();

        if ($taken !== count($ids)) {
            throw MoveNotPossibleException::because('Only money that came into this account, and is not moved already, is moved.');
        }

        return $ids;
    }

    /** The currency the move is in — the investments account's own — once both accounts can take it. */
    private static function assertMovable(string $subjectId, FinancialAccount $from, FinancialAccount $to): string
    {
        if ($from->tax_subject_id !== $subjectId || $to->tax_subject_id !== $subjectId) {
            throw MoveNotPossibleException::because('A move is between two accounts of one taxpayer.');
        }

        // Read raw: the column is nullable, and only an investments account is sure to have one.
        $currency = $from->getAttribute('currency_code');
        $toCurrency = $to->getAttribute('currency_code');

        if ($from->kind !== AccountKind::INVESTMENTS || ! is_string($currency)) {
            throw MoveNotPossibleException::because('Money is moved out of an investments account.');
        }

        if (! $to->kind->isStream()) {
            throw MoveNotPossibleException::because("A {$to->kind->value} account does not receive transactions.");
        }

        // An account of no currency of its own takes any; one of a currency takes only that one.
        if (is_string($toCurrency) && $toCurrency !== $currency) {
            throw MoveNotPossibleException::because('A move stays in one currency.');
        }

        return $currency;
    }

    private static function half(
        string $subjectId,
        string $accountId,
        string $bookedAt,
        int $amountMinor,
        string $currency,
        string $description,
    ): FinancialTransaction {
        $transaction = FinancialTransaction::query()->create([
            'tax_subject_id' => $subjectId,
            'account_id' => $accountId,
            'booked_at' => $bookedAt,
            'amount_minor' => $amountMinor,
            'currency_code' => $currency,
            'description_ciphertext' => $description,
            'counterparty_ciphertext' => '',
            'classification_status' => TransactionClassificationStatus::CLASSIFIED,
            // A person's decision, so the list shows it and the person can take it back — not a row
            // the application produced from something declared.
            'source' => RecordSource::MANUAL,
        ]);

        TransactionSplit::query()->create([
            'tax_subject_id' => $subjectId,
            'transaction_id' => $transaction->id,
            'amount_minor' => $amountMinor,
            'category_code' => DepositMovements::TRANSFER,
        ]);

        return $transaction;
    }
}
