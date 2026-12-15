<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Wallet\Actions;

use DateTimeImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Kern\TaxRomania\TaxEngine\Services\FinalYearGuard;
use Kern\TaxRomania\Wallet\DataTransferObjects\EditHoldingInput;
use Kern\TaxRomania\Wallet\Enums\HoldingRefusal;
use Kern\TaxRomania\Wallet\Enums\WalletAuditEvent;
use Kern\TaxRomania\Wallet\Exceptions\HoldingRefusedException;
use Kern\TaxRomania\Wallet\Models\FinancialTransaction;
use Kern\TaxRomania\Wallet\Models\InvestmentLot;
use Kern\TaxRomania\Wallet\Services\DepositMovements;
use Kern\TaxRomania\Wallet\Services\Holdings\LotAmounts;
use Kern\TaxRomania\Wallet\Services\Holdings\LotLocks;
use Kern\TaxRomania\Wallet\Services\WalletAudit;

/**
 * Corrects a purchase — its units, price per unit, date or fees — while nothing has been computed from it
 * (ADR 0025 §9). Once it was sold, credited a payout, or counted in a sale's average cost (`LotLocks`), what
 * was computed would have to be undone with it, and the edit is refused instead; so is a date that would
 * put it before a sale from its account, which would have counted it.
 *
 * **The money follows.** A purchase paid from a tracked account left it as one movement (`AddHolding`): that
 * movement takes the new cost and date in the same transaction, so the account never shows what the
 * purchase no longer cost. A movement no longer as it was written — split, or another amount or day — is
 * refused rather than overwritten; one since deleted is let go. A movement in a year assessed final, or
 * moved into one, is refused too (`FinalYearGuard`), as every change to that year's money is.
 *
 * The lot is read under a lock with the rest of its position, and every check made after it: a sale, or
 * the nightly payout run, waits for the edit, or the edit sees what it wrote. The payout run checks the
 * lot's units again under the same lock, so a payout counted from the old units is never credited.
 *
 * Tenant-scoped: another taxpayer's lot is not found.
 */
final readonly class EditHolding
{
    public function __construct(
        private LotLocks $locks,
        private DepositMovements $movements,
        private WalletAudit $audit,
        private FinalYearGuard $finalYears,
    ) {
    }

    public function __invoke(EditHoldingInput $input): InvestmentLot
    {
        return DB::transaction(function () use ($input): InvestmentLot {
            $lot = $this->lockWithItsPosition($input->lotId);
            $before = self::facts($lot);
            $costBefore = LotAmounts::minor($lot->units, $lot->price_per_unit) + $lot->fees_minor;
            $units = $input->units ?? $lot->units;
            $price = $input->pricePerUnit ?? $lot->price_per_unit;
            $boughtOn = $input->boughtOn ?? $lot->bought_on->toDateString();
            $fees = $input->feesMinor ?? $lot->fees_minor;

            $lock = $this->locks->of([$lot])[$lot->id] ?? null;

            if ($lock !== null) {
                throw HoldingRefusedException::because($lock);
            }

            $lastSale = $this->locks->lastSale($lot);

            if ($lastSale !== null && $lastSale >= $boughtOn) {
                throw HoldingRefusedException::because(HoldingRefusal::LOT_COUNTED_IN_A_SALE);
            }

            if (! LotAmounts::withinCeiling($units, $price, $fees)) {
                throw HoldingRefusedException::because(HoldingRefusal::AMOUNT_TOO_LARGE);
            }

            $lot->fill(['units' => $units, 'price_per_unit' => $price, 'bought_on' => $boughtOn, 'fees_minor' => $fees]);
            $after = self::facts($lot);

            if ($after === $before) {
                return $lot;
            }

            $cost = LotAmounts::minor($units, $price) + $fees;
            $funding = $this->moveFunding($lot, $before['bought_on'], $costBefore, $boughtOn, $cost);
            $lot->save();

            $this->audit->record(
                subjectId: $lot->tax_subject_id,
                actorId: $input->actorId,
                eventType: WalletAuditEvent::HOLDING_EDITED->value,
                resourceType: WalletAuditEvent::HOLDING_EDITED->resourceType(),
                resourceId: $lot->id,
                // Flat, as the chain keeps it: each fact as it is now, and as it was beside it.
                payload: [
                    'account_id' => $lot->financial_account_id,
                    'instrument_id' => $lot->instrument_id,
                    ...$after,
                    ...array_combine(array_map(static fn (string $key): string => "{$key}_before", array_keys($before)), $before),
                    // The ledger row that moved with it, or the one let go because it was gone.
                    'funding_transaction_id' => $funding,
                    'funding_released' => $funding !== null && $lot->funding_transaction_id === null,
                    'cost_minor' => $cost,
                    'cost_minor_before' => $costBefore,
                ],
            );

            return $lot;
        });
    }

    /**
     * The lot, and every other of its account's lots of the instrument, locked in the order a sale locks
     * them (`SellHolding`): a sale already running finishes first, and the edit then sees it, or waits for
     * the edit — so a lot is never moved to before a sale that did not count it. The same order both ways,
     * so neither waits on the other in a circle.
     */
    private function lockWithItsPosition(string $lotId): InvestmentLot
    {
        $found = InvestmentLot::query()->findOrFail($lotId);

        $position = InvestmentLot::query()
            ->where('financial_account_id', $found->financial_account_id)
            ->where('instrument_id', $found->instrument_id)
            ->orderBy('bought_on')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        return $position->firstWhere('id', $lotId) ?? throw (new ModelNotFoundException())->setModel(InvestmentLot::class, [$lotId]);
    }

    /**
     * The movement that paid for the lot, at its new cost and date — or the link let go, once it is gone.
     * Refused when it is no longer the movement written for the lot as it was, or when it would leave or
     * enter a year already assessed final: that year's figures were computed from what it held.
     *
     * @return string|null the movement's id, as it was linked
     */
    private function moveFunding(InvestmentLot $lot, string $boughtOnBefore, int $costBefore, string $boughtOn, int $cost): ?string
    {
        $linked = $lot->funding_transaction_id;

        if ($linked === null) {
            return null;
        }

        $movement = FinancialTransaction::query()->lockForUpdate()->find($linked);

        if ($movement === null) {
            $lot->funding_transaction_id = null;

            return $linked;
        }

        if ($movement->amount_minor !== -$costBefore || $movement->booked_at->toDateString() !== $boughtOnBefore) {
            throw HoldingRefusedException::because(HoldingRefusal::FUNDING_MOVEMENT_CHANGED);
        }

        $this->finalYears->assertYearIsOpen($lot->tax_subject_id, new DateTimeImmutable($boughtOnBefore));
        $this->finalYears->assertYearIsOpen($lot->tax_subject_id, new DateTimeImmutable($boughtOn));

        if (! $this->movements->restate($movement, $boughtOn, -$cost)) {
            throw HoldingRefusedException::because(HoldingRefusal::FUNDING_MOVEMENT_CHANGED);
        }

        return $linked;
    }

    /** @return array{units: string, price_per_unit: string, bought_on: string, fees_minor: int} what a person entered, as compared and audited */
    private static function facts(InvestmentLot $lot): array
    {
        return [
            // Compared as numbers: "10" and "10.000000" are the same ten units.
            'units' => self::plain($lot->units),
            'price_per_unit' => self::plain($lot->price_per_unit),
            'bought_on' => $lot->bought_on->toDateString(),
            'fees_minor' => $lot->fees_minor,
        ];
    }

    private static function plain(string $decimal): string
    {
        return str_contains($decimal, '.') ? rtrim(rtrim($decimal, '0'), '.') : $decimal;
    }
}
