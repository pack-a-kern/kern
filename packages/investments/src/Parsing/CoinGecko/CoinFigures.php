<?php

declare(strict_types=1);

namespace Kern\Investments\Parsing\CoinGecko;

/**
 * A coin's figures as CoinGecko's listing gives them, in the currency asked for: its market value, a day's
 * volume and its low and high, the coins out there and the most there will ever be, and its all-time high
 * with the day it was reached. Each a decimal's text, or null where CoinGecko gave none — a coin with no
 * cap on its supply has no maximum.
 */
final readonly class CoinFigures
{
    public function __construct(
        public ?string $marketCap,
        public ?string $volume24h,
        public ?string $low24h,
        public ?string $high24h,
        public ?string $circulatingSupply,
        public ?string $maxSupply,
        public ?string $allTimeHigh,
        /** `Y-m-d`, in UTC. */
        public ?string $allTimeHighOn,
    ) {
    }

    /**
     * As the column holds them.
     *
     * @return array<string, string|null>
     */
    public function toStored(): array
    {
        return [
            'market_cap' => $this->marketCap,
            'volume_24h' => $this->volume24h,
            'low_24h' => $this->low24h,
            'high_24h' => $this->high24h,
            'circulating_supply' => $this->circulatingSupply,
            'max_supply' => $this->maxSupply,
            'all_time_high' => $this->allTimeHigh,
            'all_time_high_on' => $this->allTimeHighOn,
        ];
    }

    /** Read back from the column: a value that is not what was written is none, never trusted. */
    public static function fromStored(mixed $stored): ?self
    {
        if (! is_array($stored)) {
            return null;
        }

        $decimal = static fn (string $key): ?string => is_string($stored[$key] ?? null) && is_numeric($stored[$key]) ? $stored[$key] : null;
        $on = $stored['all_time_high_on'] ?? null;

        return new self(
            marketCap: $decimal('market_cap'),
            volume24h: $decimal('volume_24h'),
            low24h: $decimal('low_24h'),
            high24h: $decimal('high_24h'),
            circulatingSupply: $decimal('circulating_supply'),
            maxSupply: $decimal('max_supply'),
            allTimeHigh: $decimal('all_time_high'),
            allTimeHighOn: is_string($on) && preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $on) === 1 ? $on : null,
        );
    }
}
