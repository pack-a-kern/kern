<?php

declare(strict_types=1);

namespace Kern\Investments\Parsing\CoinGecko;

/**
 * A coin as CoinGecko lists or finds it. Its rank is absent for a coin too small to have one; its logo's
 * address and its figures, for one listed by market value — the address https, the fetcher judging its host.
 */
final readonly class ListedCoin
{
    public function __construct(
        public string $id,
        public string $ticker,
        public string $name,
        public ?int $rank,
        public ?string $image = null,
        public ?CoinFigures $figures = null,
    ) {
    }
}
