<?php

declare(strict_types=1);

namespace Kern\Investments\Tests\Integration\CoinGeckoImportTest;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Kern\Investments\Config\InvestmentsConfig;
use Kern\Investments\Enums\InstrumentKind;
use Kern\Investments\Enums\Market;
use Kern\Investments\Models\FinancialInstrument;
use Kern\Investments\Models\InstrumentPrice;
use Kern\Investments\Parsing\ParseFailure;
use Kern\Investments\Services\CoinGeckoImport;
use Kern\Investments\Services\CoinLogos;
use Kern\Investments\Services\IssuerProfiles;
use Kern\Legislation\Models\SourceDocument;
use Kern\Legislation\Models\SourceDocumentVersion;

/** A coin as `/coins/markets` lists it. */
function coin(string $id, string $ticker, int $rank, float $price): array
{
    return [
        'id' => $id, 'symbol' => $ticker, 'name' => ucfirst($id), 'market_cap_rank' => $rank, 'current_price' => $price,
        'price_change_percentage_24h' => 1.5, 'last_updated' => '2026-12-18T09:58:00.000Z',
        'image' => "https://coin-images.coingecko.com/coins/images/1/large/{$id}.png",
        'market_cap' => $price * 1000, 'ath' => $price * 2, 'ath_date' => '2026-01-20T09:11:54.494Z',
    ];
}

/**
 * CoinGecko, listing three coins two to a page (the suite's `listed` and `page_size`), and pricing any
 * coin asked for by `/simple/price`. The coins are read from the container at each request, so a test
 * changes them by calling this again — a second `Http::fake()` would not replace the first.
 *
 * @param list<array<string, mixed>> $listed
 */
function coingecko(array $listed): void
{
    app()->instance('test.coingecko', $listed);

    Http::fake(static function (Request $request) {
        /** @var list<array<string, mixed>> $listed */
        $listed = app('test.coingecko');
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            // A logo: tether's, in this suite, an SVG — never kept.
            parse_url($request->url(), PHP_URL_HOST) === 'coin-images.coingecko.com' => str_contains($path, 'tether')
                ? Http::response('<svg xmlns="http://www.w3.org/2000/svg"/>', 200, ['Content-Type' => 'image/svg+xml'])
                : Http::response(PNG, 200, ['Content-Type' => 'image/png']),
            str_ends_with($path, '/coins/markets') && isset($query['ids']) => Http::response(array_values(array_filter($listed, static fn (array $one): bool => $one['id'] === $query['ids']))),
            str_ends_with($path, '/coins/markets') => Http::response(array_slice($listed, ((int) $query['page'] - 1) * 2, 2)),
            str_ends_with($path, '/simple/price') && app()->bound('test.coingecko.silent') => Http::response([]),
            // A coin's past: refused for the coin named, else the same past for every coin.
            str_ends_with($path, '/market_chart') && app()->bound('test.coingecko.chart') => str_contains($path, '/' . app('test.coingecko.chart') . '/')
                ? Http::response(['status' => ['error_code' => 429]], 429)
                : Http::response(['prices' => past((int) $query['days'])]),
            str_ends_with($path, '/simple/price') => Http::response(array_fill_keys(explode(',', (string) $query['ids']), [
                'usd' => 2.5, 'usd_24h_change' => -3.25, 'last_updated_at' => 1_797_591_600,
            ])),
            default => Http::response('', 404),
        };
    });
}

const PNG = "\x89PNG\r\n\x1a\n-a-logo";

/** A made-up Demo key: plain words, so no scanner takes it for a real one. */
const DEMO_KEY = 'not-a-real-key';

/**
 * A coin's past as `/coins/{id}/market_chart` gives it: one price a day over a year, one an hour over a
 * week. The week's last hour is the one the hourly run prices — 11:00 on 18 December.
 *
 * @return list<array{int, float}>
 */
function past(int $days): array
{
    $at = static fn (string $when): int => (new DateTimeImmutable($when, new DateTimeZone('UTC')))->getTimestamp() * 1000;

    return $days > 90
        ? [[$at('2025-12-19 00:00'), 1.0], [$at('2026-12-17 00:00'), 1.6], [$at('2026-12-18 00:00'), 2.0]]
        : [[$at('2026-12-17 08:00:12'), 2.0], [$at('2026-12-18 08:00:09'), 2.2], [$at('2026-12-18 11:00:00'), 9.9]];
}

beforeEach(function (): void {
    $this->travelTo('2026-12-18 10:10:00');
    Storage::fake(IssuerProfiles::LOGO_DISK);
});

/** The calls made to CoinGecko's API, not to its images. */
function apiCalls(): int
{
    return Http::recorded(static fn (Request $request): bool => parse_url($request->url(), PHP_URL_HOST) === 'api.coingecko.com')->count();
}

it('lists the coins by market value, two to a call, each priced under the hour CoinGecko stamps it', function (): void {
    coingecko([coin('bitcoin', 'btc', 1, 97000.0), coin('ethereum', 'eth', 2, 3500.25), coin('tether', 'usdt', 3, 1.0)]);

    $lines = app(CoinGeckoImport::class)->listing();
    $bitcoin = FinancialInstrument::query()->where('symbol', 'bitcoin')->firstOrFail();
    $price = InstrumentPrice::query()->where('instrument_id', $bitcoin->id)->firstOrFail();

    expect(FinancialInstrument::query()->where('kind', InstrumentKind::CRYPTO)->count())->toBe(3)
        ->and($bitcoin->market)->toBe(Market::COINGECKO)
        ->and($bitcoin->ticker)->toBe('BTC')
        ->and($bitcoin->market_rank)->toBe(1)
        ->and($bitcoin->currency)->toBe('USD')
        ->and($bitcoin->coin_figures)->toMatchArray(['market_cap' => '97000000', 'all_time_high' => '194000', 'all_time_high_on' => '2026-01-20', 'max_supply' => null])
        ->and($price->trading_date->format('Y-m-d'))->toBe('2026-12-18')
        ->and($price->trading_hour)->toBe(9)
        ->and((float) $price->price)->toBe(97000.0)
        ->and(SourceDocumentVersion::query()->whereKey($price->evidence_id)->exists())->toBeTrue()
        ->and($lines[0])->toContain('3 coins listed, 3 priced');

    expect(apiCalls())->toBe(2);
});

it('keeps a coin that leaves the listing, its prices with it, and takes its rank away', function (): void {
    coingecko([coin('bitcoin', 'btc', 1, 97000.0), coin('ethereum', 'eth', 2, 3500.0), coin('tether', 'usdt', 3, 1.0)]);
    app(CoinGeckoImport::class)->listing();

    coingecko([coin('bitcoin', 'btc', 1, 98000.0), coin('ethereum', 'eth', 2, 3600.0), coin('solana', 'sol', 3, 200.0)]);
    app(CoinGeckoImport::class)->listing();
    $tether = FinancialInstrument::query()->where('symbol', 'tether')->firstOrFail();

    expect($tether->market_rank)->toBeNull()
        ->and(InstrumentPrice::query()->where('instrument_id', $tether->id)->exists())->toBeTrue()
        ->and(FinancialInstrument::query()->where('kind', InstrumentKind::CRYPTO)->count())->toBe(4);
});

it('prices every coin on the market again, each hour keeping its own price', function (): void {
    coingecko([coin('bitcoin', 'btc', 1, 97000.0), coin('ethereum', 'eth', 2, 3500.0), coin('tether', 'usdt', 3, 1.0)]);
    app(CoinGeckoImport::class)->listing();

    $lines = app(CoinGeckoImport::class)->prices();
    // A second reading within the same hour replaces the first.
    app(CoinGeckoImport::class)->prices();
    $bitcoin = FinancialInstrument::query()->where('symbol', 'bitcoin')->firstOrFail();
    $hours = InstrumentPrice::query()->where('instrument_id', $bitcoin->id)->orderBy('trading_hour')->get();

    // The listing's price, stamped 09:58 UTC, and the hourly run's, stamped 11:00.
    expect($hours->pluck('trading_hour')->all())->toBe([9, 11])
        ->and($hours->pluck('trading_date')->map->format('Y-m-d')->unique()->all())->toBe(['2026-12-18'])
        ->and($hours[1]->price)->toBe('2.5')
        ->and($hours[1]->change_percent)->toBe('-3.25')
        ->and($lines[0])->toContain('3 of 3 coins priced');
});

it('keeps each coin’s logo once, fetched without the Demo key, and never an SVG', function (): void {
    config()->set('investments.coingecko.demo_key', DEMO_KEY);
    app()->forgetInstance(InvestmentsConfig::class);
    coingecko([coin('bitcoin', 'btc', 1, 97000.0), coin('ethereum', 'eth', 2, 3500.0), coin('tether', 'usdt', 3, 1.0)]);

    $lines = app(CoinGeckoImport::class)->listing();
    $again = app(CoinGeckoImport::class)->listing();
    $logos = Http::recorded(static fn (Request $request): bool => parse_url($request->url(), PHP_URL_HOST) === 'coin-images.coingecko.com');

    expect(Storage::disk(IssuerProfiles::LOGO_DISK)->get(CoinLogos::path('bitcoin')))->toBe(PNG)
        ->and(CoinLogos::has('ethereum'))->toBeTrue()
        ->and(CoinLogos::has('tether'))->toBeFalse()
        ->and($lines[1])->toContain('2 of 3 logos on file, 2 of them new')
        ->and($again[1])->toContain('2 of 3 logos on file, 0 of them new')
        // Once each, then tether's again — its SVG was not kept, so it is asked for again.
        ->and($logos->count())->toBe(4)
        ->and($logos->every(static fn (array $sent): bool => ! $sent[0]->hasHeader('x-cg-demo-api-key')))->toBeTrue();
});

it('sends the Demo key as a header, never in the address it keeps', function (): void {
    config()->set('investments.coingecko.demo_key', DEMO_KEY);
    app()->forgetInstance(InvestmentsConfig::class);
    coingecko([coin('bitcoin', 'btc', 1, 97000.0)]);

    app(CoinGeckoImport::class)->listing();

    Http::assertSent(static fn (Request $request): bool => $request->hasHeader('x-cg-demo-api-key', DEMO_KEY)
        && ! str_contains($request->url(), DEMO_KEY));
    expect(SourceDocument::query()->where('canonical_url', 'like', '%CG-testkey%')->exists())->toBeFalse();
});

it('lists a coin once when it moved between two calls’ pages, at its higher place', function (): void {
    // Tether is on the first page and, ranks shifting before the second call, on the second as well.
    coingecko([coin('bitcoin', 'btc', 1, 97000.0), coin('tether', 'usdt', 2, 1.0), coin('tether', 'usdt', 3, 1.0)]);

    app(CoinGeckoImport::class)->listing();

    expect(FinancialInstrument::query()->where('symbol', 'tether')->sole()->market_rank)->toBe(2)
        ->and(FinancialInstrument::query()->where('kind', InstrumentKind::CRYPTO)->count())->toBe(2);
});

it('fails an hour in which CoinGecko priced none of the coins asked for', function (): void {
    coingecko([coin('bitcoin', 'btc', 1, 97000.0)]);
    app(CoinGeckoImport::class)->listing();
    app()->instance('test.coingecko.silent', true);

    expect(fn () => app(CoinGeckoImport::class)->prices())->toThrow(ParseFailure::class);
});

it('writes nothing when a page of the listing does not read', function (): void {
    Http::fake(['*' => Http::response(['error' => 'Throttled'])]);

    expect(fn () => app(CoinGeckoImport::class)->listing())->toThrow(ParseFailure::class)
        ->and(FinancialInstrument::query()->count())->toBe(0);
});

it('adds a coin a person found, priced at once', function (): void {
    coingecko([coin('pepe', 'pepe', 30, 0.00001234)]);

    $id = app(CoinGeckoImport::class)->add('pepe');
    $pepe = FinancialInstrument::query()->findOrFail($id);

    expect($pepe->symbol)->toBe('pepe')
        ->and($pepe->ticker)->toBe('PEPE')
        ->and(InstrumentPrice::query()->where('instrument_id', $id)->value('price'))->toStartWith('0.0000123');
});

it('refuses to add a coin CoinGecko does not price', function (): void {
    coingecko([]);

    expect(fn () => app(CoinGeckoImport::class)->add('nothing'))->toThrow(ParseFailure::class)
        ->and(FinancialInstrument::query()->count())->toBe(0);
});

it('reads the past of the coins never read, as many a run as configured, each once', function (): void {
    coingecko([coin('bitcoin', 'btc', 1, 97000.0), coin('ethereum', 'eth', 2, 3500.0), coin('tether', 'usdt', 3, 1.0)]);
    app()->instance('test.coingecko.chart', 'none');
    app(CoinGeckoImport::class)->listing();
    $charts = static fn (): int => Http::recorded(static fn (Request $request): bool => str_ends_with((string) parse_url($request->url(), PHP_URL_PATH), '/market_chart'))->count();

    $first = app(CoinGeckoImport::class)->prices();
    $bitcoin = FinancialInstrument::query()->where('symbol', 'bitcoin')->firstOrFail();
    $prices = InstrumentPrice::query()->where('instrument_id', $bitcoin->id)->orderBy('trading_date')->orderBy('trading_hour')->get()
        ->map(static fn (InstrumentPrice $price): array => [$price->trading_date->format('Y-m-d'), $price->trading_hour, $price->price, $price->change_percent])->all();

    // Two coins of three a run, a week by the hour and a year by the day each; an hour already priced keeps
    // its price — the listing's at 09:00, the run's at 11:00 — and a move is over the price a day before.
    expect($first[1])->toBe('CoinGecko: the past of 2 of 3 coins read; the rest next hour')
        ->and($charts())->toBe(4)
        ->and($prices)->toBe([
            ['2025-12-19', 0, '1', null],
            ['2026-12-17', 0, '1.6', null],
            ['2026-12-17', 8, '2', null],
            ['2026-12-18', 0, '2', '25.00'],
            ['2026-12-18', 8, '2.2', '10.00'],
            ['2026-12-18', 9, '97000', '1.50'],
            ['2026-12-18', 11, '2.5', '-3.25'],
        ])
        ->and($bitcoin->history_read_at)->not->toBeNull()
        ->and(FinancialInstrument::query()->where('symbol', 'tether')->value('history_read_at'))->toBeNull()
        ->and(Http::recorded(static fn (Request $request): bool => str_contains($request->url(), '/coins/bitcoin/market_chart?vs_currency=usd&days=365'))->count())->toBe(1);

    expect(app(CoinGeckoImport::class)->prices()[1])->toBe('CoinGecko: the past of 1 coins read')
        ->and(app(CoinGeckoImport::class)->prices())->toHaveCount(1)
        ->and($charts())->toBe(6);
});

it('stops reading the past at a call CoinGecko refuses, and reads that coin’s the next hour', function (): void {
    coingecko([coin('bitcoin', 'btc', 1, 97000.0), coin('ethereum', 'eth', 2, 3500.0)]);
    app()->instance('test.coingecko.chart', 'bitcoin');
    app(CoinGeckoImport::class)->listing();

    $lines = app(CoinGeckoImport::class)->prices();

    expect($lines[0])->toContain('2 of 2 coins priced')
        ->and($lines[1])->toBe('CoinGecko: the past of 0 of 2 coins read; stopped at bitcoin (UnexpectedStatusException), the rest next hour')
        ->and(FinancialInstrument::query()->whereNotNull('history_read_at')->count())->toBe(0)
        ->and(InstrumentPrice::query()->count())->toBe(4);

    app()->instance('test.coingecko.chart', 'none');

    expect(app(CoinGeckoImport::class)->prices()[1])->toBe('CoinGecko: the past of 2 coins read');
});
