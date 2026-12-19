<?php

declare(strict_types=1);

namespace Kern\Investments\Enums;

/** Where a security trades. Tezaur trades nowhere and has none. */
enum Market: string
{
    case BVB = 'BVB';

    /**
     * CoinGecko's aggregate of the crypto exchanges: not a market a coin trades on but the price the
     * market puts on it, which is what a holding is valued at. A coin's symbol here is CoinGecko's id.
     */
    case COINGECKO = 'COINGECKO';
}
