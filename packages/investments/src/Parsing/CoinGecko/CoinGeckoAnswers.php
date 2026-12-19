<?php

declare(strict_types=1);

namespace Kern\Investments\Parsing\CoinGecko;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use Kern\Investments\Parsing\ParseFailure;

/**
 * CoinGecko's answers, read into values this package trusts.
 *
 * An answer that is not the shape asked for fails whole (ADR 0025 §6), and the import that met it writes
 * nothing. A single coin in it that does not read — no price, an id or a ticker of characters CoinGecko
 * does not use — is left out: one coin's gap is no reason to keep the other thousand's prices from a day.
 *
 * A price arrives as a JSON number and is kept as a decimal's text, to {@see self::PLACES} places: enough
 * for a coin worth a millionth of a dollar, and the places a holding's price per unit takes, so a price
 * shown can be typed back as one.
 */
final class CoinGeckoAnswers
{
    public const int PLACES = 10;

    /** A coin's CoinGecko id, as CoinGecko writes one: the only coin names this package takes in. */
    public const string ID_PATTERN = '[a-z0-9][a-z0-9.-]{0,99}';

    public const string ID = '/\A' . self::ID_PATTERN . '\z/';

    private const string TICKER = '/\A[A-Za-z0-9.$_-]{1,32}\z/';

    private const int NAME_LENGTH = 200;

    private const int IMAGE_LENGTH = 500;

    /** The significant digits a double is good for. */
    private const int DIGITS = 15;

    /**
     * `/coins/markets`: the coins by market value, each with its price and its figures.
     *
     * @return list<array{coin: ListedCoin, quote: CoinQuote}>
     */
    public function markets(string $json): array
    {
        $listed = [];

        foreach (self::listIn(self::decode($json, 'markets'), 'markets') as $entry) {
            $coin = is_array($entry) ? self::coin($entry['id'] ?? null, $entry['symbol'] ?? null, $entry['name'] ?? null, $entry['market_cap_rank'] ?? null, $entry['image'] ?? null, self::figures($entry)) : null;
            $quote = $coin === null ? null : self::quote($coin->id, $entry['current_price'] ?? null, $entry['price_change_percentage_24h'] ?? null, self::time($entry['last_updated'] ?? null));

            if ($coin !== null && $quote !== null) {
                $listed[] = ['coin' => $coin, 'quote' => $quote];
            }
        }

        return $listed;
    }

    /**
     * `/simple/price`: each coin asked for, priced in `$currency` — a coin CoinGecko no longer prices is
     * simply not there.
     *
     * @return array<string, CoinQuote> by coin id
     */
    public function prices(string $json, string $currency): array
    {
        $answer = self::decode($json, 'prices');

        if (array_is_list($answer) && $answer !== []) {
            throw ParseFailure::at('CoinGecko prices', 'not a price by coin');
        }

        $key = strtolower($currency);
        $quotes = [];

        foreach ($answer as $id => $entry) {
            $quote = is_array($entry) && is_string($id) && preg_match(self::ID, $id) === 1
                ? self::quote($id, $entry[$key] ?? null, $entry["{$key}_24h_change"] ?? null, self::epoch($entry['last_updated_at'] ?? null))
                : null;

            if ($quote !== null) {
                $quotes[$id] = $quote;
            }
        }

        return $quotes;
    }

    /**
     * `/search`: the coins whose name or ticker answers a person's words, as CoinGecko orders them.
     *
     * @return list<ListedCoin>
     */
    public function search(string $json, int $most): array
    {
        $answer = self::decode($json, 'search');
        $found = [];

        foreach (self::listIn($answer['coins'] ?? null, 'search') as $entry) {
            $coin = is_array($entry) ? self::coin($entry['id'] ?? null, $entry['symbol'] ?? null, $entry['name'] ?? null, $entry['market_cap_rank'] ?? null) : null;

            if ($coin !== null) {
                $found[] = $coin;
            }

            if (count($found) === $most) {
                break;
            }
        }

        return $found;
    }

    /**
     * `/coins/{id}/market_chart`: a coin's past prices, each at the moment CoinGecko stamps it — one a day
     * over a span of more than 90 days, one an hour over a shorter one. A point that does not read is left out.
     *
     * @return list<CoinQuote> none with a move: the import works each one out from the prices themselves
     */
    public function chart(string $json, string $id): array
    {
        $quotes = [];

        foreach (self::listIn(self::decode($json, 'chart')['prices'] ?? null, 'chart', 'prices') as $point) {
            $quote = is_array($point) && array_is_list($point) && count($point) === 2 && is_int($point[0])
                ? self::quote($id, $point[1], null, self::epoch(intdiv($point[0], 1000)))
                : null;

            if ($quote !== null) {
                $quotes[] = $quote;
            }
        }

        return $quotes;
    }

    /** @return array<array-key, mixed> */
    private static function decode(string $json, string $what): array
    {
        try {
            $answer = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw ParseFailure::at("CoinGecko {$what}", 'not JSON');
        }

        return is_array($answer) ? $answer : throw ParseFailure::at("CoinGecko {$what}", 'not an object or a list');
    }

    /** @return list<mixed> */
    private static function listIn(mixed $value, string $what, string $of = 'coins'): array
    {
        return is_array($value) && array_is_list($value) ? $value : throw ParseFailure::at("CoinGecko {$what}", "not a list of {$of}");
    }

    private static function coin(mixed $id, mixed $ticker, mixed $name, mixed $rank, mixed $image = null, ?CoinFigures $figures = null): ?ListedCoin
    {
        if (! is_string($id) || preg_match(self::ID, $id) !== 1 || ! is_string($ticker) || preg_match(self::TICKER, $ticker) !== 1) {
            return null;
        }

        $name = is_string($name) ? trim(preg_replace('/[\p{C}]+/u', ' ', $name) ?? '') : '';

        return new ListedCoin(
            id: $id,
            ticker: strtoupper($ticker),
            name: $name === '' ? strtoupper($ticker) : mb_substr($name, 0, self::NAME_LENGTH),
            rank: is_int($rank) && $rank > 0 ? $rank : null,
            image: is_string($image) && strlen($image) <= self::IMAGE_LENGTH && parse_url($image, PHP_URL_SCHEME) === 'https' ? $image : null,
            figures: $figures,
        );
    }

    /**
     * A listed coin's figures, each read on its own: one CoinGecko leaves out — a coin with no cap on its
     * supply — is none, and keeps none of the others from being kept. Money and counts to two places; a
     * price, to a price's.
     *
     * @param array<array-key, mixed> $entry
     */
    private static function figures(array $entry): CoinFigures
    {
        $high = self::time($entry['ath_date'] ?? null);

        return new CoinFigures(
            marketCap: self::decimal($entry['market_cap'] ?? null, 2),
            volume24h: self::decimal($entry['total_volume'] ?? null, 2),
            low24h: self::decimal($entry['low_24h'] ?? null, self::PLACES),
            high24h: self::decimal($entry['high_24h'] ?? null, self::PLACES),
            circulatingSupply: self::decimal($entry['circulating_supply'] ?? null, 2),
            maxSupply: self::decimal($entry['max_supply'] ?? null, 2),
            allTimeHigh: self::decimal($entry['ath'] ?? null, self::PLACES),
            allTimeHighOn: $high?->format('Y-m-d'),
        );
    }

    private static function quote(string $id, mixed $price, mixed $change, ?DateTimeImmutable $at): ?CoinQuote
    {
        $price = self::decimal($price, self::PLACES);

        return $price === null || $at === null ? null : new CoinQuote($id, $price, self::change($change), $at);
    }

    /**
     * A positive number as a decimal's text, its trailing zeros dropped; none for zero, below a place's worth,
     * or not a number. No more places than a double holds digits ({@see self::DIGITS}) — past them, printing
     * 1234567.891 to twelve places writes noise, not the price.
     *
     * @return numeric-string|null
     */
    private static function decimal(mixed $value, int $places): ?string
    {
        if ((! is_int($value) && ! is_float($value)) || ! is_finite((float) $value) || $value <= 0 || $value >= 1e15) {
            return null;
        }

        $whole = $value >= 1 ? (int) floor(log10((float) $value)) + 1 : 0;
        $places = max(0, min($places, self::DIGITS - $whole));
        $text = $places === 0 ? sprintf('%.0F', $value) : rtrim(rtrim(sprintf("%.{$places}F", $value), '0'), '.');

        return $text === '0' || ! is_numeric($text) ? null : $text;
    }

    private static function change(mixed $value): ?string
    {
        return (is_int($value) || is_float($value)) && is_finite((float) $value) && abs($value) < 1e6 ? sprintf('%.2F', $value) : null;
    }

    private static function time(mixed $value): ?DateTimeImmutable
    {
        if (! is_string($value)) {
            return null;
        }

        $at = DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s.v\Z', $value, new DateTimeZone('UTC'))
            ?: DateTimeImmutable::createFromFormat('Y-m-d\TH:i:s\Z', $value, new DateTimeZone('UTC'));

        return $at === false ? null : $at;
    }

    private static function epoch(mixed $value): ?DateTimeImmutable
    {
        return is_int($value) && $value > 0 ? (new DateTimeImmutable('@' . $value))->setTimezone(new DateTimeZone('UTC')) : null;
    }
}
