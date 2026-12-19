<?php

declare(strict_types=1);

namespace Kern\Investments\Tests\Unit\Parsing\CoinGeckoAnswersTest;

use Kern\Investments\Parsing\CoinGecko\CoinFigures;
use Kern\Investments\Parsing\CoinGecko\CoinGeckoAnswers;
use Kern\Investments\Parsing\ParseFailure;

/** @param array<string, mixed> $overrides */
function market(array $overrides = []): array
{
    return [
        'id' => 'bitcoin', 'symbol' => 'btc', 'name' => 'Bitcoin', 'market_cap_rank' => 1,
        'current_price' => 97123.45, 'price_change_percentage_24h' => -1.2345, 'last_updated' => '2026-12-18T09:59:12.345Z',
        ...$overrides,
    ];
}

it('reads a coin of the listing with its rank, its price and the hour CoinGecko priced it', function (): void {
    [$entry] = (new CoinGeckoAnswers())->markets((string) json_encode([market()]));

    expect($entry['coin']->id)->toBe('bitcoin')
        ->and($entry['coin']->ticker)->toBe('BTC')
        ->and($entry['coin']->name)->toBe('Bitcoin')
        ->and($entry['coin']->rank)->toBe(1)
        ->and($entry['quote']->price)->toBe('97123.45')
        ->and($entry['quote']->changePercent)->toBe('-1.23')
        ->and($entry['quote']->pricedAt->format('Y-m-d H:i:s'))->toBe('2026-12-18 09:59:12');
});

it('keeps a coin’s logo address only when it is https', function (mixed $image, ?string $kept): void {
    [$entry] = (new CoinGeckoAnswers())->markets((string) json_encode([market(['image' => $image])]));

    expect($entry['coin']->image)->toBe($kept);
})->with([
    'https' => ['https://coin-images.coingecko.com/coins/images/1/large/bitcoin.png', 'https://coin-images.coingecko.com/coins/images/1/large/bitcoin.png'],
    'plain http' => ['http://coin-images.coingecko.com/coins/images/1/large/bitcoin.png', null],
    'a script' => ['javascript:alert(1)', null],
    'not text' => [42, null],
    'too long' => ['https://coin-images.coingecko.com/' . str_repeat('a', 500), null],
]);

it('reads a listed coin’s figures, each on its own, and none it does not give', function (): void {
    [$entry] = (new CoinGeckoAnswers())->markets((string) json_encode([market([
        'market_cap' => 1923456789012, 'total_volume' => 41234567890.123, 'low_24h' => 95000.5, 'high_24h' => 98000,
        'circulating_supply' => 19800000.25, 'max_supply' => null, 'ath' => 108135.3, 'ath_date' => '2026-01-20T09:11:54.494Z',
    ])]));
    $figures = $entry['coin']->figures;

    expect($figures)->not->toBeNull()
        ->and($figures?->marketCap)->toBe('1923456789012')
        ->and($figures?->volume24h)->toBe('41234567890.12')
        ->and($figures?->low24h)->toBe('95000.5')
        ->and($figures?->high24h)->toBe('98000')
        ->and($figures?->circulatingSupply)->toBe('19800000.25')
        ->and($figures?->maxSupply)->toBeNull()
        ->and($figures?->allTimeHigh)->toBe('108135.3')
        ->and($figures?->allTimeHighOn)->toBe('2026-01-20');
});

it('drops a figure that is not a number, and keeps the coin', function (): void {
    [$entry] = (new CoinGeckoAnswers())->markets((string) json_encode([market(['market_cap' => 'a lot', 'ath' => -1, 'ath_date' => 'yesterday'])]));

    expect($entry['coin']->figures?->marketCap)->toBeNull()
        ->and($entry['coin']->figures?->allTimeHigh)->toBeNull()
        ->and($entry['coin']->figures?->allTimeHighOn)->toBeNull();
});

it('reads stored figures back only as they were written', function (): void {
    $figures = CoinFigures::fromStored(['market_cap' => '12.5', 'max_supply' => 'drop table', 'all_time_high_on' => '2026-01-20<script>', 'volume_24h' => 7]);

    expect($figures?->marketCap)->toBe('12.5')
        ->and($figures?->maxSupply)->toBeNull()
        ->and($figures?->volume24h)->toBeNull()
        ->and($figures?->allTimeHighOn)->toBeNull()
        ->and(CoinFigures::fromStored(null))->toBeNull()
        ->and(CoinFigures::fromStored('{}'))->toBeNull();
});

it('keeps a coin worth a fraction of a cent to the places a double holds, and a large price without noise', function (): void {
    $read = (new CoinGeckoAnswers())->markets((string) json_encode([
        market(['id' => 'tiny', 'current_price' => 0.00001234]),
        market(['id' => 'large', 'current_price' => 1234567.891]),
    ]));

    expect($read[0]['quote']->price)->toBe('0.00001234')
        ->and($read[1]['quote']->price)->toBe('1234567.891');
});

it('leaves out a coin that does not read, and keeps the others', function (array $broken): void {
    $read = (new CoinGeckoAnswers())->markets((string) json_encode([market($broken), market(['id' => 'ethereum', 'symbol' => 'eth'])]));

    expect(array_map(static fn (array $entry): string => $entry['coin']->id, $read))->toBe(['ethereum']);
})->with([
    'no price' => [['current_price' => null]],
    'a price of nothing' => [['current_price' => 0]],
    'a price in words' => [['current_price' => 'a lot']],
    'an id CoinGecko does not use' => [['id' => '../etc/passwd']],
    'an id in capitals' => [['id' => 'Bitcoin']],
    'a ticker with a space' => [['symbol' => 'b tc']],
    'no time' => [['last_updated' => null]],
]);

it('names a coin with no name by its ticker, and strips control characters from a name', function (): void {
    $read = (new CoinGeckoAnswers())->markets((string) json_encode([market(['name' => '']), market(['id' => 'x', 'name' => "Coin\u{0007}Name"])]));

    expect($read[0]['coin']->name)->toBe('BTC')
        ->and($read[1]['coin']->name)->toBe('Coin Name');
});

it('fails whole on an answer that is not a list of coins', function (string $json): void {
    expect(fn () => (new CoinGeckoAnswers())->markets($json))->toThrow(ParseFailure::class);
})->with(['not JSON' => ['<html>'], 'an object' => ['{"error":"rate limited"}'], 'a number' => ['42']]);

it('reads the hour’s prices by coin, in the currency asked for', function (): void {
    $quotes = (new CoinGeckoAnswers())->prices((string) json_encode([
        'bitcoin' => ['usd' => 97000.5, 'usd_24h_change' => 0.5, 'last_updated_at' => 1_797_588_000],
        'gone' => [],
        'Bad Id' => ['usd' => 1, 'last_updated_at' => 1_797_588_000],
    ]), 'USD');

    expect(array_keys($quotes))->toBe(['bitcoin'])
        ->and($quotes['bitcoin']->price)->toBe('97000.5')
        ->and($quotes['bitcoin']->changePercent)->toBe('0.50')
        ->and($quotes['bitcoin']->pricedAt->format('Y-m-d'))->toBe('2026-12-18');
});

it('reads an empty answer of prices as none, and a list as a failure', function (): void {
    expect((new CoinGeckoAnswers())->prices('{}', 'USD'))->toBe([])
        ->and(fn () => (new CoinGeckoAnswers())->prices('[1]', 'USD'))->toThrow(ParseFailure::class);
});

it('offers at most as many coins as a search may, in CoinGecko’s order', function (): void {
    $found = (new CoinGeckoAnswers())->search((string) json_encode(['coins' => [
        ['id' => 'pepe', 'symbol' => 'PEPE', 'name' => 'Pepe', 'market_cap_rank' => 30],
        ['id' => 'pepe-2', 'symbol' => 'PEPE2', 'name' => 'Pepe 2.0', 'market_cap_rank' => null],
        ['id' => 'pepe-3', 'symbol' => 'PEPE3', 'name' => 'Pepe 3'],
    ]]), 2);

    expect(array_map(static fn ($coin): string => $coin->id, $found))->toBe(['pepe', 'pepe-2'])
        ->and($found[1]->rank)->toBeNull();
});

it('reads a coin’s past prices, each at the hour CoinGecko stamps it, and leaves out a point that does not read', function (): void {
    $json = json_encode(['prices' => [
        [1_797_552_000_000, 97000.5],
        [1_797_555_600_000, 0],
        ['1797559200000', 97100.0],
        [1_797_562_800_000],
        [1_797_566_400_000, 97200.25],
    ], 'market_caps' => [], 'total_volumes' => []], JSON_THROW_ON_ERROR);

    $quotes = (new CoinGeckoAnswers())->chart($json, 'bitcoin');

    expect($quotes)->toHaveCount(2)
        ->and($quotes[0]->id)->toBe('bitcoin')
        ->and($quotes[0]->price)->toBe('97000.5')
        ->and($quotes[0]->changePercent)->toBeNull()
        ->and($quotes[0]->pricedAt->format('Y-m-d H:i P'))->toBe('2026-12-18 00:00 +00:00')
        ->and($quotes[1]->price)->toBe('97200.25');
});

it('fails whole on a past with no list of prices', function (string $json): void {
    expect(fn () => (new CoinGeckoAnswers())->chart($json, 'bitcoin'))->toThrow(ParseFailure::class, 'not a list of prices');
})->with(['no prices' => ['{"market_caps":[]}'], 'prices by key' => ['{"prices":{"a":[1,2]}}'], 'an error' => ['{"error":"coin not found"}']]);
