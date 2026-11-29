<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Wallet\Actions;

use Illuminate\Support\Facades\DB;
use Kern\Investments\Contracts\MarketData;
use Kern\Investments\Enums\InstrumentStatus;
use Kern\Platform\Crypto\BlindIndex\BlindIndexHasher;
use Kern\Platform\Crypto\BlindIndex\Normalizer;
use Kern\TaxRomania\Wallet\DataTransferObjects\AddHoldingInput;
use Kern\TaxRomania\Wallet\Enums\HoldingRefusal;
use Kern\TaxRomania\Wallet\Enums\WalletAuditEvent;
use Kern\TaxRomania\Wallet\Exceptions\HoldingRefusedException;
use Kern\TaxRomania\Wallet\Models\InvestmentLot;
use Kern\TaxRomania\Wallet\Services\DepositMovements;
use Kern\TaxRomania\Wallet\Services\Holdings\HoldingAccounts;
use Kern\TaxRomania\Wallet\Services\Holdings\LotAmounts;
use Kern\TaxRomania\Wallet\Services\WalletAudit;

/**
 * Adds a purchase (ADR 0025 §9): the instrument chosen from those on offer or trading, its currency taken
 * from its terms; the person gives only the units, the price per unit, the date, the fees and where it is
 * held. The money account it is paid into is found, or opened, for that place and currency
 * (`HoldingAccounts`) — the person never chooses one.
 *
 * **No duplicate.** A purchase that carries its broker's reference is found again by it — by its blind
 * index at the same place, never by decrypting — and the lot already there is answered, unchanged. That
 * is how a broker integrated later adopts what a person entered, rather than adding it a second time; the
 * unique index on (`tax_subject_id`, `held_at`, `external_ref_blind_index`) holds the same line in the
 * database.
 *
 * Tenant-scoped: the account is the active taxpayer's.
 */
final readonly class AddHolding
{
    public function __construct(
        private MarketData $market,
        private BlindIndexHasher $blindIndex,
        private HoldingAccounts $accounts,
        private WalletAudit $audit,
        private DepositMovements $movements,
    ) {
    }

    public function __invoke(AddHoldingInput $input): InvestmentLot
    {
        $instrument = $this->market->instruments([$input->instrumentId])[$input->instrumentId] ?? null;

        if ($instrument === null || ! in_array($instrument->status, [InstrumentStatus::ON_OFFER, InstrumentStatus::ACTIVE], true)) {
            throw HoldingRefusedException::because(HoldingRefusal::INSTRUMENT_NOT_OFFERED);
        }

        $index = $input->externalRef === null ? null : $this->blindIndex->compute(Normalizer::text($input->externalRef));
        $existing = $index === null ? null : InvestmentLot::query()
            ->where('held_at', $input->heldAt)
            ->where('external_ref_blind_index', $index)
            ->first();

        // The same position adopted again is the lot it already is; the reference on another currency or
        // instrument is someone's mistake, and refused rather than answered with the wrong lot.
        if ($existing !== null) {
            return $existing->currency === $instrument->currency && $existing->instrument_id === $instrument->id
                ? $existing
                : throw HoldingRefusedException::because(HoldingRefusal::REFERENCE_IN_USE);
        }

        if (! LotAmounts::withinCeiling($input->units, $input->pricePerUnit, $input->feesMinor)) {
            throw HoldingRefusedException::because(HoldingRefusal::AMOUNT_TOO_LARGE);
        }

        // One transaction: an account opened for a purchase that is then not written does not stay behind.
        // The account's own opening is a savepoint inside it, so a race lost there is rolled back alone
        // and the account the winner opened is found (`HoldingAccounts`).
        return DB::transaction(function () use ($input, $instrument, $index): InvestmentLot {
            $account = $this->accounts->for($input->taxSubjectId, $input->heldAt, $instrument->currency, $input->actorId);

            $lot = InvestmentLot::query()->create([
                'tax_subject_id' => $account->tax_subject_id,
                'financial_account_id' => $account->id,
                'instrument_id' => $instrument->id,
                'units' => $input->units,
                'price_per_unit' => $input->pricePerUnit,
                'bought_on' => $input->boughtOn,
                'fees_minor' => $input->feesMinor,
                'currency' => $instrument->currency,
                'held_at' => $input->heldAt,
                'external_ref_ciphertext' => $input->externalRef,
                'external_ref_blind_index' => $index,
            ]);

            // The money that bought it leaves the funding account the person named, the way a deposit's
            // principal leaves its funding account: one outgoing `TRANSFER` for the cost — units at their
            // price, fees included — in the instrument's currency, linked back so the overview reads it as
            // money that left but is still the taxpayer's. Null funding account: nothing to record, and the
            // lot's value is the one addition that legitimately raises the total (a lot bought from an
            // account never tracked), exactly as a deposit opened without a funding account is.
            if ($input->fundingAccountId !== null) {
                $cost = LotAmounts::minor($input->units, $input->pricePerUnit) + $input->feesMinor;
                $funding = $this->movements->write(
                    subjectId: $lot->tax_subject_id,
                    accountId: $input->fundingAccountId,
                    bookedAt: $input->boughtOn,
                    amountMinor: -$cost,
                    currencyCode: $instrument->currency,
                    description: $instrument->name,
                    category: DepositMovements::TRANSFER,
                );

                $lot->funding_transaction_id = DepositMovements::id($funding);
                $lot->save();
            }

            $this->audit->record(
                subjectId: $lot->tax_subject_id,
                actorId: $input->actorId,
                eventType: WalletAuditEvent::HOLDING_ADDED->value,
                resourceType: WalletAuditEvent::HOLDING_ADDED->resourceType(),
                resourceId: $lot->id,
                payload: [
                    'account_id' => $account->id,
                    'instrument_id' => $instrument->id,
                    'units' => $lot->units,
                    'price_per_unit' => $lot->price_per_unit,
                    'bought_on' => $input->boughtOn,
                    'fees_minor' => $lot->fees_minor,
                    'held_at' => $lot->held_at->value,
                ],
            );

            return $lot;
        });
    }
}
