<?php

declare(strict_types=1);

namespace Kern\Investments\Services;

use Kern\Investments\Enums\Market;
use Kern\Investments\Models\FinancialInstrument;

/**
 * Where the app serves an instrument's logo: a coin's, as CoinGecko's listing gave it; a share's or a
 * listed bond's, its issuer's from BVB. Only when one is kept, so a screen asks for an image that is there
 * rather than one that 404s; none for an instrument without one.
 */
final class InstrumentLogo
{
    /** Its issuer's profile is read for its logo: load `issuerProfile` first, or a share has none. */
    public static function url(FinancialInstrument $instrument): ?string
    {
        $symbol = $instrument->symbol;

        if ($symbol === null) {
            return null;
        }

        if ($instrument->market === Market::COINGECKO) {
            return CoinLogos::has($symbol) ? route('investments.coin-logo', ['coin' => $symbol]) : null;
        }

        return $instrument->relationLoaded('issuerProfile') && $instrument->issuerProfile?->logo_path !== null
            ? route('investments.issuer-logo', ['key' => $symbol])
            : null;
    }
}
