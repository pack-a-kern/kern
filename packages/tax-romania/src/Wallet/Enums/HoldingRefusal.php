<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Wallet\Enums;

/** Why a holding was not added, edited or sold — the `reason` the API answers with. */
enum HoldingRefusal: string
{
    case NOT_AN_INVESTMENTS_ACCOUNT = 'NOT_AN_INVESTMENTS_ACCOUNT';

    /** Only an issue on offer or trading may be bought; one matured or delisted may not. */
    case INSTRUMENT_NOT_OFFERED = 'INSTRUMENT_NOT_OFFERED';

    /** A Tezaur bond is not traded: the Treasury repays it at maturity, and not before. */
    case TEZAUR_ENDS_AT_MATURITY = 'TEZAUR_ENDS_AT_MATURITY';

    /** More units than the account holds of the instrument, bought by the day of the sale. */
    case NOT_ENOUGH_UNITS = 'NOT_ENOUGH_UNITS';

    /** A gain on a share or a company bond, and no approved rate or holding period to say what was withheld. */
    case NO_APPROVED_SECURITIES_RATE = 'NO_APPROVED_SECURITIES_RATE';

    /** A purchase, a sale or its fees past `wallet.holdings.max_amount_minor`. */
    case AMOUNT_TOO_LARGE = 'AMOUNT_TOO_LARGE';

    /** Sale fees larger than what the units sold for: a sale that pays to give its units away is a mistake. */
    case FEES_EXCEED_PROCEEDS = 'FEES_EXCEED_PROCEEDS';

    /** The broker's reference is another holding's — in another account, or of another instrument. */
    case REFERENCE_IN_USE = 'REFERENCE_IN_USE';

    /** Sold on a day before a payment the units were already credited: the units held it, so they were held then. */
    case SOLD_BEFORE_A_CREDITED_PAYMENT = 'SOLD_BEFORE_A_CREDITED_PAYMENT';

    /*
     * A purchase is edited only while nothing has been computed from it (`LotLocks`): what was, would have
     * to be undone and computed again, and an edit never does that.
     */

    /** Sold: its proceeds, its gain and what was withheld were computed from it. */
    case LOT_SOLD = 'LOT_SOLD';

    /** Credited a coupon, a dividend or a repayment, counted from its units. */
    case LOT_CREDITED = 'LOT_CREDITED';

    /** Held on the day of a sale from its account, which counted it in the average cost of the units sold. */
    case LOT_COUNTED_IN_A_SALE = 'LOT_COUNTED_IN_A_SALE';

    /** The money that paid for it is no longer the movement written for it: a person split it, or it was merged. */
    case FUNDING_MOVEMENT_CHANGED = 'FUNDING_MOVEMENT_CHANGED';

    /**
     * Its payouts were moved on out of the investments account (`MoveMoney`): deleted, they would leave the
     * account holding less than nothing. The move is deleted first, then the purchase.
     */
    case PAYOUTS_MOVED_ON = 'PAYOUTS_MOVED_ON';
}
