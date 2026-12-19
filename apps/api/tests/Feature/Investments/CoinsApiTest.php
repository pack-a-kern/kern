<?php

declare(strict_types=1);

namespace Tests\Feature\Investments\CoinsApiTest;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Kern\Investments\Config\InvestmentsConfig;
use Kern\Investments\Enums\InstrumentKind;
use Kern\Investments\Enums\InstrumentStatus;
use Kern\Investments\Enums\Market;
use Kern\Investments\Models\FinancialInstrument;
use Kern\Investments\Models\InstrumentPrice;
use Kern\Investments\Services\CoinLogos;
use Kern\Investments\Services\IssuerProfiles;
use Kern\Legislation\Database\Factories\SourceDocumentVersionFactory;

/**
 * Crypto on the market: coins listed by their rank, searched by ticker, credited to CoinGecko — and a coin
 * not listed found on CoinGecko and added by a person, on a budget of their own. Every coin is made up.
 */

/** @param array<string, mixed> $overrides */
function coin(string $id, string $ticker, ?int $rank, array $overrides = []): FinancialInstrument
{
    return FinancialInstrument::query()->create([
        'kind' => InstrumentKind::CRYPTO, 'market' => Market::COINGECKO, 'symbol' => $id, 'ticker' => $ticker, 'name' => ucfirst($id),
        'issuer_name' => ucfirst($id), 'currency' => 'USD', 'status' => InstrumentStatus::ACTIVE, 'market_rank' => $rank, ...$overrides,
    ]);
}

/** CoinGecko answering a search and a coin's markets; anything else, nothing. */
function coingecko(): void
{
    Http::fake(static function (Request $request) {
        $path = (string) parse_url($request->url(), PHP_URL_PATH);

        return match (true) {
            str_ends_with($path, '/search') => Http::response(['coins' => [
                ['id' => 'alpha-coin', 'symbol' => 'ALC', 'name' => 'Alpha Coin', 'market_cap_rank' => 1500],
                ['id' => 'beta-coin', 'symbol' => 'BTC2', 'name' => 'Beta Coin', 'market_cap_rank' => null],
            ]]),
            str_ends_with($path, '/coins/markets') => Http::response([[
                'id' => 'beta-coin', 'symbol' => 'btc2', 'name' => 'Beta Coin', 'market_cap_rank' => null, 'current_price' => 0.0042,
                'price_change_percentage_24h' => 2.0, 'last_updated' => '2026-12-18T09:00:00.000Z',
            ]]),
            default => Http::response('', 404),
        };
    });
}

beforeEach(function (): void {
    $this->travelTo('2026-12-18 10:00:00');
    $this->user = ordinaryUser();
});

it('answers only someone signed in', function (): void {
    $this->getJson('/api/v1/investments/coins/search?q=alpha')->assertUnauthorized();
    $this->postJson('/api/v1/investments/coins', ['coin' => 'alpha-coin'])->assertUnauthorized();
});

it('lists the coins by their rank, those no longer ranked last, with their ticker and CoinGecko credited', function (): void {
    coin('zeta', 'ZET', 2);
    coin('aleph', 'ALP', null);
    coin('omega', 'OMG', 1);

    $answer = $this->actingAs($this->user)->getJson('/api/v1/investments/instruments?kind=CRYPTO')->assertOk();

    expect(array_column((array) $answer->json('data'), 'symbol'))->toBe(['omega', 'zeta', 'aleph'])
        ->and($answer->json('data.0.ticker'))->toBe('OMG')
        ->and($answer->json('data.0.marketRank'))->toBe(1)
        ->and($answer->json('coingeckoUrl'))->toBe('https://www.coingecko.com');
});

it('finds a coin by its ticker or its CoinGecko id', function (): void {
    coin('omega-chain', 'OMG', 1);

    foreach (['omg', 'OMEGA-CHAIN'] as $words) {
        expect($this->actingAs($this->user)->getJson('/api/v1/investments/instruments?q=' . $words)->assertOk()->json('total'))->toBe(1);
    }
});

it('links a coin to its page on CoinGecko, and a share to none', function (): void {
    $omega = coin('omega', 'OMG', 1);
    $share = FinancialInstrument::query()->create([
        'kind' => InstrumentKind::SHARE, 'market' => Market::BVB, 'symbol' => 'EXMPL', 'isin' => 'ROEXMPL00001', 'name' => 'Exemplu SA',
        'issuer_name' => 'Exemplu SA', 'currency' => 'RON', 'status' => InstrumentStatus::ACTIVE,
    ]);

    $this->actingAs($this->user)->getJson("/api/v1/investments/instruments/{$omega->id}")->assertOk()
        ->assertJsonPath('coingecko.coinUrl', 'https://www.coingecko.com/en/coins/omega')
        ->assertJsonPath('coingecko.siteUrl', 'https://www.coingecko.com');
    $this->actingAs($this->user)->getJson("/api/v1/investments/instruments/{$share->id}")->assertOk()->assertJsonPath('coingecko', null);
});

it('shows a coin’s figures, how far its latest price is from its high, and how much of its supply is out', function (): void {
    $omega = coin('omega', 'OMG', 1, ['coin_figures' => [
        'market_cap' => '1500000000', 'volume_24h' => '25000000', 'low_24h' => '70', 'high_24h' => '82',
        'circulating_supply' => '15000000', 'max_supply' => '20000000', 'all_time_high' => '100', 'all_time_high_on' => '2026-01-20',
    ]]);
    InstrumentPrice::query()->create(['instrument_id' => $omega->id, 'trading_date' => '2026-12-18', 'trading_hour' => 9, 'price' => '75', 'priced_at' => '2026-12-18 09:00:00',
        'evidence_id' => SourceDocumentVersionFactory::new()->createOne()->id]);

    $this->actingAs($this->user)->getJson("/api/v1/investments/instruments/{$omega->id}")->assertOk()
        ->assertJsonPath('coinFigures.marketCap', '1500000000')
        ->assertJsonPath('coinFigures.low24h', '70')
        ->assertJsonPath('coinFigures.supplyPercent', '75.00')
        ->assertJsonPath('coinFigures.fromHighPercent', '-25.00')
        ->assertJsonPath('coinFigures.allTimeHighOn', '2026-01-20');
});

it('shows no coin figures for a coin not yet listed, nor a supply share for one with no cap', function (): void {
    $unlisted = coin('omega', 'OMG', null);
    $uncapped = coin('kappa', 'KPA', 2, ['coin_figures' => ['circulating_supply' => '15000000', 'max_supply' => null, 'all_time_high' => '100']]);

    $this->actingAs($this->user)->getJson("/api/v1/investments/instruments/{$unlisted->id}")->assertOk()->assertJsonPath('coinFigures', null);
    $this->actingAs($this->user)->getJson("/api/v1/investments/instruments/{$uncapped->id}")->assertOk()
        ->assertJsonPath('coinFigures.supplyPercent', null)
        ->assertJsonPath('coinFigures.fromHighPercent', null);
});

it('serves a coin’s kept logo from this server, links it only when kept, and nothing else from the disk', function (): void {
    Storage::fake(IssuerProfiles::LOGO_DISK);
    Storage::disk(IssuerProfiles::LOGO_DISK)->put(CoinLogos::path('bitcoin'), (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==', true));
    Storage::disk(IssuerProfiles::LOGO_DISK)->put(CoinLogos::path('evil'), '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
    coin('bitcoin', 'BTC', 1);
    coin('ethereum', 'ETH', 2);

    $listed = $this->actingAs($this->user)->getJson('/api/v1/investments/instruments?kind=CRYPTO')->assertOk();
    $logo = $this->actingAs($this->user)->get('/api/v1/investments/coins/bitcoin/logo')->assertOk();

    expect($listed->json('data.0.logoUrl'))->toEndWith('/api/v1/investments/coins/bitcoin/logo')
        ->and($listed->json('data.1.logoUrl'))->toBeNull()
        ->and($logo->headers->get('Content-Type'))->toBe('image/png')
        ->and($logo->headers->get('X-Content-Type-Options'))->toBe('nosniff');
    $this->actingAs($this->user)->get('/api/v1/investments/coins/bitcoin/logo', ['If-None-Match' => (string) $logo->headers->get('ETag')])->assertStatus(304);
    $this->actingAs($this->user)->get('/api/v1/investments/coins/evil/logo')->assertNotFound();
    $this->actingAs($this->user)->get('/api/v1/investments/coins/ethereum/logo')->assertNotFound();
    $this->actingAs($this->user)->get('/api/v1/investments/coins/..%2F..%2Fsecret/logo')->assertNotFound();
});

it('searches CoinGecko, saying which coins are already on the market, and keeps nothing', function (): void {
    coingecko();
    $alpha = coin('alpha-coin', 'ALC', null);

    $answer = $this->actingAs($this->user)->getJson('/api/v1/investments/coins/search?q=' . rawurlencode('coin & co'))->assertOk();

    expect($answer->json('data'))->toBe([
        ['coin' => 'alpha-coin', 'ticker' => 'ALC', 'name' => 'Alpha Coin', 'rank' => 1500, 'instrumentId' => $alpha->id],
        ['coin' => 'beta-coin', 'ticker' => 'BTC2', 'name' => 'Beta Coin', 'rank' => null, 'instrumentId' => null],
    ])->and($answer->json('coingeckoUrl'))->toBe('https://www.coingecko.com')
        ->and(FinancialInstrument::query()->count())->toBe(1);

    Http::assertSent(static fn (Request $request): bool => str_contains($request->url(), 'query=coin%20%26%20co'));
});

it('adds a coin a search found, priced at once, and answers one already there with no call', function (): void {
    coingecko();

    $added = $this->actingAs($this->user)->postJson('/api/v1/investments/coins', ['coin' => 'beta-coin'])->assertCreated();
    $id = $added->json('id');
    assert(is_string($id));

    expect(FinancialInstrument::query()->findOrFail($id)->ticker)->toBe('BTC2')
        ->and(InstrumentPrice::query()->where('instrument_id', $id)->value('price'))->toBe('0.0042');

    $this->actingAs($this->user)->postJson('/api/v1/investments/coins', ['coin' => 'beta-coin'])->assertOk()->assertJsonPath('id', $id);
    // The one call is the first adding's.
    Http::assertSentCount(1);
});

it('refuses a coin id CoinGecko does not use, and short or missing words', function (): void {
    Http::fake();

    $this->actingAs($this->user)->postJson('/api/v1/investments/coins', ['coin' => '../admin'])->assertUnprocessable();
    $this->actingAs($this->user)->postJson('/api/v1/investments/coins', ['coin' => 'Bitcoin'])->assertUnprocessable();
    $this->actingAs($this->user)->getJson('/api/v1/investments/coins/search?q=a')->assertUnprocessable();
    $this->actingAs($this->user)->getJson('/api/v1/investments/coins/search')->assertUnprocessable();

    Http::assertNothingSent();
});

it('says CoinGecko did not answer, without repeating what was asked', function (): void {
    Http::fake(['*' => Http::response('busy', 429)]);

    $answer = $this->actingAs($this->user)->getJson('/api/v1/investments/coins/search?q=private-words')->assertStatus(503);

    expect($answer->json('reason'))->toBe('COINGECKO_UNAVAILABLE')
        ->and((string) $answer->getContent())->not->toContain('private-words');
    $this->actingAs($this->user)->postJson('/api/v1/investments/coins', ['coin' => 'gamma-coin'])->assertStatus(503);
});

it('holds each person to their budget of lookups', function (): void {
    coingecko();

    for ($i = 0; $i < 20; $i++) {
        $this->actingAs($this->user)->getJson('/api/v1/investments/coins/search?q=alpha')->assertOk();
    }

    $this->actingAs($this->user)->getJson('/api/v1/investments/coins/search?q=alpha')->assertTooManyRequests();
    $this->actingAs(ordinaryUser())->getJson('/api/v1/investments/coins/search?q=alpha')->assertOk();
});

it('keeps a search’s answer a while, so the same words asked again make no call', function (): void {
    coingecko();

    $this->actingAs($this->user)->getJson('/api/v1/investments/coins/search?q=alpha')->assertOk();
    $again = $this->actingAs(ordinaryUser())->getJson('/api/v1/investments/coins/search?q=' . rawurlencode(' ALPHA '))->assertOk();

    expect($again->json('data.0.coin'))->toBe('alpha-coin');
    Http::assertSentCount(1);
});

it('adds no coin once the market keeps as many coins not listed as it may', function (): void {
    coingecko();
    config(['investments.coingecko.added_most' => 2]);
    app()->forgetInstance(InvestmentsConfig::class);
    // Two not listed — the most allowed — and one listed, which does not count.
    coin('alpha-coin', 'ALC', null);
    coin('gamma-coin', 'GMC', null);
    coin('delta-coin', 'DLC', 4);

    $this->actingAs($this->user)->postJson('/api/v1/investments/coins', ['coin' => 'beta-coin'])
        ->assertUnprocessable()->assertJsonValidationErrors('coin');
    // One already there is still answered.
    $this->actingAs($this->user)->postJson('/api/v1/investments/coins', ['coin' => 'alpha-coin'])->assertOk();

    Http::assertNothingSent();
    expect(FinancialInstrument::query()->count())->toBe(3);
});

it('holds everyone’s lookups together to the server’s budget, whoever asks', function (): void {
    coingecko();
    config(['investments.api.lookups_overall.max_attempts' => 3]);
    app()->forgetInstance(InvestmentsConfig::class);

    for ($i = 0; $i < 3; $i++) {
        $this->actingAs(ordinaryUser())->getJson("/api/v1/investments/coins/search?q=alpha-{$i}")->assertOk();
    }

    $this->actingAs(ordinaryUser())->getJson('/api/v1/investments/coins/search?q=alpha')->assertTooManyRequests();
});
