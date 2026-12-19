<?php

declare(strict_types=1);

namespace Kern\Investments\Config;

/** The read endpoints' bounds, as `InvestmentsConfig` validated them. */
final readonly class ApiLimits
{
    /**
     * @param int<1, 200> $pageSize
     * @param array{int, int} $reads each person's reads: attempts, and the seconds they are counted over
     * @param array{int, int} $refreshes each person's profiles read from BVB on request, likewise
     * @param array{int, int} $lookups each person's CoinGecko searches and coins added from one, likewise
     * @param array{int, int} $lookupsOverall everyone's together: CoinGecko's budget is the server's, not a person's
     */
    public function __construct(
        public int $pageSize,
        public int $maxSpanDays,
        public int $profileRefreshHours,
        public array $reads,
        public array $refreshes,
        public array $lookups,
        public array $lookupsOverall,
    ) {
    }
}
