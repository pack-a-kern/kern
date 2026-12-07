<?php

declare(strict_types=1);

namespace Kern\Companies\Access\Services;

/**
 * What an administrator sets on a plan: its name, the limits (null is none) and a price that is only shown.
 * The controller has validated each value; this only carries them.
 */
final readonly class PlanLimits
{
    public function __construct(
        public string $name,
        public ?int $monthlyPriceBani,
        public ?int $requestsPerMinute,
        public ?int $requestsPerDay,
        public ?int $keysPerAccount,
    ) {
    }

    /** @return array{name: string, monthly_price_bani: int|null, requests_per_minute: int|null, requests_per_day: int|null, keys_per_account: int|null} */
    public function attributes(): array
    {
        return [
            'name' => $this->name,
            'monthly_price_bani' => $this->monthlyPriceBani,
            'requests_per_minute' => $this->requestsPerMinute,
            'requests_per_day' => $this->requestsPerDay,
            'keys_per_account' => $this->keysPerAccount,
        ];
    }
}
