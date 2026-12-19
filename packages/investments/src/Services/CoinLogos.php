<?php

declare(strict_types=1);

namespace Kern\Investments\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Kern\Investments\Config\CoinGeckoSource;
use Kern\Investments\Parsing\CoinGecko\ListedCoin;
use Kern\Legislation\Fetching\AllowlistedHttpFetcher;
use Throwable;

/**
 * A coin's logo, as CoinGecko shows it: fetched once, when the coin is first listed or added, and kept on
 * the disk the issuers' logos are kept on, to be served from this server — a reader's browser never asks
 * CoinGecko for one. Best-effort: a logo that does not come, or is not a plain image, leaves the coin
 * with its ticker's letters. Fetched without the Demo key, which is for CoinGecko's API alone.
 */
final readonly class CoinLogos
{
    /** Raster images only: an SVG served from this origin could carry script. */
    public const array TYPES = ['image/png', 'image/jpeg', 'image/webp'];

    private const string DIRECTORY = 'coins';

    public function __construct(private AllowlistedHttpFetcher $fetcher)
    {
    }

    /** Where a coin's logo is kept on the disk, whether or not it is there yet. */
    public static function path(string $coinId): string
    {
        return self::DIRECTORY . '/' . $coinId;
    }

    public static function has(string $coinId): bool
    {
        return Storage::disk(IssuerProfiles::LOGO_DISK)->exists(self::path($coinId));
    }

    /**
     * Each coin's logo not yet kept, fetched and kept.
     *
     * @param list<ListedCoin> $coins
     *
     * @return int how many were kept now
     */
    public function keep(array $coins): int
    {
        $kept = 0;

        foreach ($coins as $coin) {
            if ($coin->image === null || self::has($coin->id)) {
                continue;
            }

            try {
                $fetched = $this->fetcher->fetch(CoinGeckoSource::CODE, $coin->image);
                $type = strtolower(trim(explode(';', $fetched->contentType ?? '')[0]));

                if ($fetched->statusCode !== 200 || ! in_array($type, self::TYPES, true) || $fetched->body === '' || strlen($fetched->body) > IssuerProfiles::LOGO_MAX_BYTES) {
                    continue;
                }

                Storage::disk(IssuerProfiles::LOGO_DISK)->put(self::path($coin->id), $fetched->body);
                $kept++;
            } catch (Throwable $failure) {
                Log::warning('A coin logo was not fetched.', ['coin' => $coin->id, 'failure' => $failure::class]);
            }
        }

        return $kept;
    }
}
