<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Wallet\Queries;

use Carbon\CarbonImmutable;
use Kern\Investments\Contracts\MarketData;
use Kern\Investments\DataTransferObjects\InstrumentTerms;
use Kern\Investments\DataTransferObjects\LatestPrice;
use Kern\Investments\Enums\Programme;
use Kern\TaxRomania\Wallet\DataTransferObjects\HoldingLine;
use Kern\TaxRomania\Wallet\Enums\HoldingRefusal;
use Kern\TaxRomania\Wallet\Enums\ValuationBasis;
use Kern\TaxRomania\Wallet\Models\InvestmentLot;
use Kern\TaxRomania\Wallet\Services\Holdings\LotAmounts;

/**
 * Lots, each with its instrument's terms and what follows from them — for `HoldingPositions`, which picks
 * the active taxpayer's and adds them up.
 *
 * **The value is recomputed each time it is read**, from the instrument's latest price — so after each
 * BVB run it is the new one, with nothing stored to go stale (ADR 0025 §9). A share is worth units ×
 * price; a bond units × face value × price, BVB's price being a percent of the face value. A Tezaur bond
 * is never listed, and a Fidelis has no price until its first trading day: both are worth their face
 * value. A corporate or municipal bond not yet priced, and a bond past its maturity — repaid, its money
 * already in the account — have none.
 *
 * The market is asked once for every instrument among them.
 */
final readonly class Holdings
{
    public function __construct(private MarketData $market)
    {
    }

    /**
     * These lots as the screen shows them, in the order given.
     *
     * @param list<InvestmentLot> $lots
     * @param array<string, HoldingRefusal> $locks why a lot can no longer be edited, by lot id (`LotLocks`)
     * @return list<HoldingLine>
     */
    public function lines(array $lots, ?CarbonImmutable $today = null, array $locks = []): array
    {
        $today = ($today ?? CarbonImmutable::now('UTC'))->startOfDay()->toDateTimeImmutable();
        $ids = array_values(array_unique(array_map(static fn (InvestmentLot $lot): string => $lot->instrument_id, $lots)));
        $instruments = $this->market->instruments($ids);
        $prices = $this->market->latestPrices($ids);

        return array_map(function (InvestmentLot $lot) use ($instruments, $prices, $today, $locks): HoldingLine {
            $instrument = $instruments[$lot->instrument_id];
            $cost = LotAmounts::minor($lot->units, $lot->price_per_unit) + $lot->fees_minor;
            $proceeds = $lot->sold_price_per_unit === null ? null : LotAmounts::minor($lot->units, $lot->sold_price_per_unit) - (int) $lot->sale_fees_minor;
            $matured = $instrument->maturityDate !== null && $instrument->maturityDate < $today;
            [$value, $basis, $valuedOn] = $lot->sold_on !== null || $matured ? [null, null, null] : $this->value($lot, $instrument, $prices[$lot->instrument_id] ?? null);

            return new HoldingLine(
                id: $lot->id,
                accountId: $lot->financial_account_id,
                instrumentId: $instrument->id,
                instrumentName: $instrument->name,
                logoUrl: $instrument->logoUrl,
                instrumentKind: $instrument->kind,
                programme: $instrument->programme,
                isin: $instrument->isin,
                // What a holder knows it by: a coin's ticker, not CoinGecko's id for it.
                symbol: $instrument->ticker ?? $instrument->symbol,
                issueCode: $instrument->issueCode,
                faceValue: $instrument->faceValue,
                ratePercent: $instrument->ratePercent,
                maturityDate: $instrument->maturityDate?->format('Y-m-d'),
                currency: $lot->currency,
                heldAt: $lot->held_at,
                units: $lot->units,
                pricePerUnit: $lot->price_per_unit,
                boughtOn: $lot->bought_on->toDateString(),
                feesMinor: $lot->fees_minor,
                costMinor: $cost,
                soldOn: $lot->sold_on?->toDateString(),
                soldPricePerUnit: $lot->sold_price_per_unit,
                saleFeesMinor: $lot->sale_fees_minor,
                saleTaxWithheldMinor: $lot->sale_tax_withheld_minor,
                proceedsMinor: $proceeds,
                resultMinor: $proceeds === null ? null : $proceeds - $cost,
                valueMinor: $value,
                valuationBasis: $basis,
                valuedOn: $valuedOn,
                marketPrice: $basis === ValuationBasis::MARKET_PRICE ? ($prices[$lot->instrument_id] ?? null)?->price : null,
                lockedBy: $locks[$lot->id] ?? null,
            );
        }, $lots);
    }

    /** @return array{0: int|null, 1: ValuationBasis|null, 2: string|null} the value, what it rests on, and the trading day of its price */
    private function value(InvestmentLot $lot, InstrumentTerms $instrument, ?LatestPrice $price): array
    {
        $face = $instrument->faceValue;
        assert($face === null || is_numeric($face));
        $quoted = $price?->price;
        assert($quoted === null || is_numeric($quoted));
        $tradedOn = $price?->tradingDate->format('Y-m-d');

        if ($instrument->kind->isPricedPerUnit()) {
            return $quoted === null ? [null, null, null] : [LotAmounts::minor($lot->units, $quoted), ValuationBasis::MARKET_PRICE, $tradedOn];
        }

        if ($face === null) {
            return [null, null, null];
        }

        if ($quoted !== null && $instrument->programme !== Programme::TEZAUR) {
            return [LotAmounts::minor($lot->units, bcdiv(bcmul($face, $quoted, 15), '100', 15)), ValuationBasis::MARKET_PRICE, $tradedOn];
        }

        // Unpriced: the state's bonds are worth their face value; a company's or a city's is not known.
        return $instrument->programme === null ? [null, null, null] : [LotAmounts::minor($lot->units, $face), ValuationBasis::FACE_VALUE, null];
    }
}
