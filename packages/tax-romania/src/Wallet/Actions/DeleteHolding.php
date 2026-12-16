<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Wallet\Actions;

use Illuminate\Support\Facades\DB;
use Kern\TaxRomania\TaxEngine\Services\FinalYearGuard;
use Kern\TaxRomania\Wallet\Enums\HoldingRefusal;
use Kern\TaxRomania\Wallet\Enums\WalletAuditEvent;
use Kern\TaxRomania\Wallet\Exceptions\HoldingRefusedException;
use Kern\TaxRomania\Wallet\Models\FinancialAccount;
use Kern\TaxRomania\Wallet\Models\FinancialTransaction;
use Kern\TaxRomania\Wallet\Models\InvestmentLotPayout;
use Kern\TaxRomania\Wallet\Services\AccountBalances;
use Kern\TaxRomania\Wallet\Services\DepositMovements;
use Kern\TaxRomania\Wallet\Services\Holdings\LotAmounts;
use Kern\TaxRomania\Wallet\Services\Holdings\LotLocks;
use Kern\TaxRomania\Wallet\Services\WalletAudit;

/**
 * Takes a purchase back — entered at the wrong place, of the wrong instrument — with every movement it made:
 * the payment that bought it and the payouts credited to it. Added again, it is paid again from where it is
 * said to have been paid, and the nightly run credits it again what its instrument paid since its purchase
 * (`PostHoldingPayouts`), so nothing is lost that was owed.
 *
 * **Refused** when a sale was computed from it — sold, or held on the day of a sale from its account, which
 * counted it in the average cost (`LotLocks::deletion()`); when its payment is no longer the movement written
 * for it; and when any of its movements is in a year assessed final (`FinalYearGuard`), which was computed
 * from them.
 *
 * Read under a lock with the rest of its position, as an edit is. The row is gone afterwards: the audit
 * entry carries what it was. Tenant-scoped: another taxpayer's lot is not found.
 */
final readonly class DeleteHolding
{
    public function __construct(
        private LotLocks $locks,
        private DepositMovements $movements,
        private WalletAudit $audit,
        private FinalYearGuard $finalYears,
    ) {
    }

    public function __invoke(string $lotId, ?string $actorId): void
    {
        DB::transaction(function () use ($lotId, $actorId): void {
            $lot = $this->locks->lockWithItsPosition($lotId);
            $lock = $this->locks->deletion($lot);

            if ($lock !== null) {
                throw HoldingRefusedException::because($lock);
            }

            $cost = LotAmounts::minor($lot->units, $lot->price_per_unit) + $lot->fees_minor;
            $funding = $lot->funding_transaction_id === null ? null : FinancialTransaction::query()->lockForUpdate()->find($lot->funding_transaction_id);

            if ($funding !== null && ! DepositMovements::readsAs($funding, $lot->bought_on->toDateString(), -$cost)) {
                throw HoldingRefusedException::because(HoldingRefusal::FUNDING_MOVEMENT_CHANGED);
            }

            $payouts = InvestmentLotPayout::query()->where('lot_id', $lot->id)->get();
            $paid = FinancialTransaction::query()
                ->whereIn('id', $payouts->pluck('transaction_id')->filter()->values()->all())
                ->lockForUpdate()
                ->get();

            foreach ([...($funding === null ? [] : [$funding]), ...$paid->all()] as $movement) {
                $this->finalYears->assertYearIsOpen($lot->tax_subject_id, $movement->booked_at);
            }

            $this->assertPayoutsStillHeld($lot->financial_account_id, array_values($paid->all()));

            $facts = [
                'account_id' => $lot->financial_account_id,
                'instrument_id' => $lot->instrument_id,
                'held_at' => $lot->held_at->value,
                'units' => $lot->units,
                'price_per_unit' => $lot->price_per_unit,
                'bought_on' => $lot->bought_on->toDateString(),
                'fees_minor' => $lot->fees_minor,
                'funding_transaction_id' => $funding?->id,
                'payouts_removed' => $payouts->count(),
                'payouts_net_minor_removed' => array_sum($payouts->map(static fn (InvestmentLotPayout $payout): int => $payout->net_minor)->all()),
            ];

            foreach ($paid as $movement) {
                $this->movements->remove(DepositMovements::id($movement));
            }

            $this->movements->remove($funding === null ? null : DepositMovements::id($funding));
            InvestmentLotPayout::query()->where('lot_id', $lot->id)->delete();
            $lot->delete();

            $this->audit->record(
                subjectId: $lot->tax_subject_id,
                actorId: $actorId,
                eventType: WalletAuditEvent::HOLDING_DELETED->value,
                resourceType: WalletAuditEvent::HOLDING_DELETED->resourceType(),
                resourceId: $lot->id,
                payload: $facts,
            );
        });
    }

    /**
     * Refuses when taking the payouts away would leave the investments account below nothing on some day —
     * because money they brought was moved on from it since. The account is locked first, as a move locks it,
     * so a move and this delete cannot both spend the same money.
     *
     * @param  list<FinancialTransaction>  $paid
     */
    private function assertPayoutsStillHeld(string $accountId, array $paid): void
    {
        if ($paid === []) {
            return;
        }

        $account = FinancialAccount::query()->lockForUpdate()->findOrFail($accountId);
        $currency = $account->getAttribute('currency_code');
        $first = min(array_map(static fn (FinancialTransaction $movement): string => $movement->booked_at->toDateString(), $paid));
        $ids = array_map(DepositMovements::id(...), $paid);

        if (is_string($currency) && AccountBalances::lowestFrom($account->id, $currency, $first, $ids) < 0) {
            throw HoldingRefusedException::because(HoldingRefusal::PAYOUTS_MOVED_ON);
        }
    }
}
