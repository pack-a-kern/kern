<?php

declare(strict_types=1);

namespace Kern\Investments\Config;

use SensitiveParameter;

/**
 * CoinGecko's API, as `InvestmentsConfig` validated it: where it answers, how many coins are listed, how
 * much of a coin's past is read, and the free Demo key when the installation has one.
 *
 * Without a key the API still answers, on a budget shared by every caller from the same address; with one
 * it answers on the key's own. The key goes out as a header, never in an address — an address is kept with
 * what it fetched, and shown — and this class hands out only the header, never the key.
 */
final readonly class CoinGeckoSource
{
    public const string CODE = 'COINGECKO';

    public const string COIN = '{coin}';

    private const string KEY_HEADER = 'x-cg-demo-api-key';

    /**
     * @param int<1, 5000> $listed how many coins are listed, by market value
     * @param int<1, 250> $pageSize coins asked for in one call — CoinGecko's own most is 250
     * @param int<0, 120> $spacingSeconds the pause between two calls of one run
     * @param int<1, 25> $searchResults coins a search offers at most
     * @param int<1, 365> $historyDays the past a coin's prices are read for once, one a day
     * @param int<2, 90> $hourlyHistoryDays the most recent part of it, read one an hour
     * @param int<0, 250> $historyPerRun coins whose past is read in one hourly run; 0 reads none
     * @param int<0, 5000> $addedMost coins not listed that the market keeps at most — added from a search,
     *                                or fallen out of the listing; 0 lets none be added
     * @param int<0, 86400> $searchCacheSeconds how long a search's answer is kept for the same words
     */
    public function __construct(
        public string $apiUrl,
        public string $siteUrl,
        private string $coinUrl,
        #[SensitiveParameter]
        private ?string $demoKey,
        public int $listed,
        public int $pageSize,
        public int $spacingSeconds,
        public string $currency,
        public int $searchResults,
        public int $historyDays,
        public int $hourlyHistoryDays,
        public int $historyPerRun,
        public int $addedMost,
        public int $searchCacheSeconds,
    ) {
    }

    /** A coin's page on CoinGecko's site, linked beside its price. The id is encoded: it is CoinGecko's, not ours. */
    public function coinUrl(string $coin): string
    {
        return str_replace(self::COIN, rawurlencode($coin), $this->coinUrl);
    }

    /** @return array<string, string> what every call sends besides the address */
    public function headers(): array
    {
        return ['Accept' => 'application/json', ...($this->demoKey === null ? [] : [self::KEY_HEADER => $this->demoKey])];
    }

    /**
     * An address under the API's root, its query encoded here: a search's words are a person's and the
     * only part of an address not ours.
     *
     * @param array<string, string|int> $query
     */
    public function url(string $path, array $query): string
    {
        return rtrim($this->apiUrl, '/') . '/' . ltrim($path, '/') . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
