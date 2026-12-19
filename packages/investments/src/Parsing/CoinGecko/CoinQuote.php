<?php

declare(strict_types=1);

namespace Kern\Investments\Parsing\CoinGecko;

use DateTimeImmutable;

/** A coin's price as CoinGecko last saw it: per coin, in the currency asked for, and its move over a day. */
final readonly class CoinQuote
{
    /** @param numeric-string $price */
    public function __construct(
        public string $id,
        public string $price,
        public ?string $changePercent,
        public DateTimeImmutable $pricedAt,
    ) {
    }
}
