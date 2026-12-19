<?php

declare(strict_types=1);

namespace Kern\Investments\Enums;

/** What an instrument is (ADR 0025 §2). No other kind until a source brings one. */
enum InstrumentKind: string
{
    case GOVERNMENT_BOND = 'GOVERNMENT_BOND';
    case CORPORATE_BOND = 'CORPORATE_BOND';

    /** A bond of a county, a city or a commune — "Obligatiuni municipale" on BVB. */
    case MUNICIPAL_BOND = 'MUNICIPAL_BOND';
    case SHARE = 'SHARE';

    /** A coin or token, priced by CoinGecko: no issuer, no payouts, no maturity. */
    case CRYPTO = 'CRYPTO';

    /**
     * Whether its price is money per unit — a share's, a coin's — rather than a percentage of a face value,
     * as a bond's is quoted.
     */
    public function isPricedPerUnit(): bool
    {
        return $this === self::SHARE || $this === self::CRYPTO;
    }
}
