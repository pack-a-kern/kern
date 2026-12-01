<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Http\DestinationNotAllowed;

it('fetches a host on the allow-list', function (): void {
    Http::fake(['example.test/*' => Http::response('{"ok":true}', 200)]);

    $response = app(HttpFetcher::class)->get('https://example.test/data');

    expect($response->successful())->toBeTrue()
        ->and($response->json())->toBe(['ok' => true]);
});

it('refuses a host not on the allow-list, before any request leaves', function (): void {
    Http::fake();

    expect(fn () => app(HttpFetcher::class)->get('https://evil.test/x'))
        ->toThrow(DestinationNotAllowed::class);

    Http::assertNothingSent();
});

it('posts a raw body with its content type', function (): void {
    Http::fake(['e-licitatie.ro/*' => Http::response('ok', 200)]);

    $response = app(HttpFetcher::class)->post('https://e-licitatie.ro/api', '{"a":1}', ['Content-Type' => 'application/json']);

    expect($response->status)->toBe(200);
    Http::assertSent(fn ($request): bool => $request->url() === 'https://e-licitatie.ro/api'
        && $request->body() === '{"a":1}'
        && $request->header('Content-Type')[0] === 'application/json');
});
