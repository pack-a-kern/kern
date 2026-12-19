<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Wallet\Services\Holdings;

use Kern\Investments\Enums\InstrumentKind;
use Kern\Investments\Enums\PayoutKind;
use Kern\TaxRomania\TaxEngine\Rules\CryptoGainIncomeTaxRule;
use Kern\TaxRomania\Wallet\Services\DepositMovements;

/**
 * Which income a holding's money is, for the tax rules (ADR 0025 §10): the category its movement is filed
 * under. Decided here once — by what the instrument is, not by who paid — so a payout and a sale of the same
 * holding can never be told apart differently.
 *
 * Public debt — the state's, and the administrative-territorial units' (art. 93 (1) a)) — is a category of
 * its own whatever the money is: a coupon, a gain on a sale. A share's or a company bond's gain is a
 * securities gain; a dividend a dividend; a company bond's coupon interest, as a deposit's is. A coin's
 * sale is a crypto gain, which no intermediary withholds: the person declares it — the whole of what it
 * sold for, not proceeds less cost ({@see self::isTaxedOnProceeds()}).
 */
final class HoldingIncome
{
    public const string PUBLIC_DEBT = 'PUBLIC_DEBT_INCOME';

    public const string SECURITIES_GAIN = 'SECURITIES_GAIN';

    public const string DIVIDENDS = 'DIVIDENDS';

    public const string CRYPTO_GAIN = CryptoGainIncomeTaxRule::CATEGORY;

    public static function isPublicDebt(InstrumentKind $kind): bool
    {
        return $kind === InstrumentKind::GOVERNMENT_BOND || $kind === InstrumentKind::MUNICIPAL_BOND;
    }

    /**
     * Whether the intermediary withholds the tax on a gain at the source (art. 97 (8^1)): on a share's or a
     * company bond's, not on public debt's (art. 93 (1) a)), and not on a coin's — declared, not withheld.
     */
    public static function isWithheldAtSource(InstrumentKind $kind): bool
    {
        return ! self::isPublicDebt($kind) && $kind !== InstrumentKind::CRYPTO;
    }

    /**
     * Whether a sale's whole proceeds are filed as its income, what it cost left out: a coin's are — the
     * installation's choice (docs/handoff/063-crypto-market.md), every amount a coin turns into money taxed
     * whole. A security's gain is the proceeds less what the units cost.
     */
    public static function isTaxedOnProceeds(InstrumentKind $kind): bool
    {
        return $kind === InstrumentKind::CRYPTO;
    }

    /** What a payout is filed under: the face value repaid is the person's own money coming back. */
    public static function ofPayout(InstrumentKind $instrument, PayoutKind $payout): string
    {
        return match (true) {
            $payout === PayoutKind::PRINCIPAL => DepositMovements::TRANSFER,
            $payout === PayoutKind::DIVIDEND => self::DIVIDENDS,
            self::isPublicDebt($instrument) => self::PUBLIC_DEBT,
            default => DepositMovements::INTEREST,
        };
    }

    /** What a gain on a sale is filed under. */
    public static function ofGain(InstrumentKind $instrument): string
    {
        return match (true) {
            self::isPublicDebt($instrument) => self::PUBLIC_DEBT,
            $instrument === InstrumentKind::CRYPTO => self::CRYPTO_GAIN,
            default => self::SECURITIES_GAIN,
        };
    }
}
