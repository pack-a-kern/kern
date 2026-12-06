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

it('streams a download to a file for an allow-listed host', function (): void {
    Http::fake(['example.test/*' => Http::response('BULKDATA', 200)]);
    $path = tempnam(sys_get_temp_dir(), 'cmp');

    $response = app(HttpFetcher::class)->download('https://example.test/dump.csv', $path);

    expect($response->status)->toBe(200)
        ->and($response->body)->toBe('');

    @unlink($path);
});

it('refuses to download from a host not on the allow-list, before any request leaves', function (): void {
    Http::fake();
    $path = tempnam(sys_get_temp_dir(), 'cmp');

    expect(fn () => app(HttpFetcher::class)->download('https://evil.test/dump.csv', $path))
        ->toThrow(DestinationNotAllowed::class);

    Http::assertNothingSent();
    @unlink($path);
});

it('posts a raw body with its content type', function (): void {
    Http::fake(['webservicesp.anaf.ro/*' => Http::response('ok', 200)]);

    $response = app(HttpFetcher::class)->post('https://webservicesp.anaf.ro/api', '{"a":1}', ['Content-Type' => 'application/json']);

    expect($response->status)->toBe(200);
    Http::assertSent(fn ($request): bool => $request->url() === 'https://webservicesp.anaf.ro/api'
        && $request->body() === '{"a":1}'
        && $request->header('Content-Type')[0] === 'application/json');
});

/** Whether any request reached this host. */
function contacted(string $host): bool
{
    return Http::recorded(static fn ($request): bool => parse_url($request->url(), PHP_URL_HOST) === $host)->isNotEmpty();
}

it('follows a redirect to an allow-listed address, checking it first', function (): void {
    Http::fake([
        'example.test/old' => Http::response('', 302, ['Location' => '/new']),
        'example.test/new' => Http::response('MOVED', 200),
    ]);

    $response = app(HttpFetcher::class)->get('https://example.test/old');

    expect($response->body)->toBe('MOVED')
        ->and($response->effectiveUrl)->toBe('https://example.test/new');
});

it('never sends a request to where a trusted host redirects off the list', function (): void {
    // A trusted host handing the request to an internal service: the hop is refused before it is made.
    Http::fake([
        'example.test/*' => Http::response('', 302, ['Location' => 'http://redis:6379/']),
        'redis*' => Http::response('INTERNAL', 200),
    ]);

    expect(fn () => app(HttpFetcher::class)->get('http://example.test/file'))
        ->toThrow(DestinationNotAllowed::class, 'redis');

    expect(contacted('redis'))->toBeFalse();
});

it('never downloads from where a trusted host redirects off the list', function (): void {
    Http::fake([
        'data.gov.ro/*' => Http::response('', 301, ['Location' => 'http://169.254.169.254/latest/meta-data/']),
        '169.254.169.254/*' => Http::response('SECRET', 200),
    ]);
    $path = tempnam(sys_get_temp_dir(), 'cmp');

    expect(fn () => app(HttpFetcher::class)->download('http://data.gov.ro/x.csv', $path))
        ->toThrow(DestinationNotAllowed::class);

    expect(contacted('169.254.169.254'))->toBeFalse();
    @unlink($path);
});

it('refuses a redirect from https down to plain http, even on the same host', function (): void {
    Http::fake(['example.test/*' => Http::response('', 302, ['Location' => 'http://example.test/plain'])]);

    expect(fn () => app(HttpFetcher::class)->get('https://example.test/secure'))
        ->toThrow(DestinationNotAllowed::class, 'down to plain http');

    Http::assertSentCount(1);
});

it('stops after the configured number of redirects', function (): void {
    Http::fake(['example.test/*' => Http::response('', 302, ['Location' => '/loop'])]);

    expect(fn () => app(HttpFetcher::class)->get('https://example.test/loop'))
        ->toThrow(DestinationNotAllowed::class, 'after 3 redirects');

    Http::assertSentCount(4); // the first request and three redirects followed
});

it('follows no redirect on a POST, answering the redirect as it is', function (): void {
    Http::fake([
        'webservicesp.anaf.ro/*' => Http::response('', 307, ['Location' => 'https://webservicesp.anaf.ro/elsewhere']),
    ]);

    $response = app(HttpFetcher::class)->post('https://webservicesp.anaf.ro/api', '{"a":1}', ['Content-Type' => 'application/json']);

    expect($response->status)->toBe(307)
        ->and($response->successful())->toBeFalse();
    Http::assertSentCount(1);
});

it('allows an IP address only when that exact address is listed', function (): void {
    Http::fake();

    // `webservicesp.anaf.ro` is listed; an address merely ending in one of its labels is not "under" it.
    expect(fn () => app(HttpFetcher::class)->get('http://10.0.0.1/'))->toThrow(DestinationNotAllowed::class);
    Http::assertNothingSent();
});

/**
 * A real local HTTP server (the fake client runs no transfer, so it cannot show a transfer being stopped):
 * `/announced` sends a file with its size in Content-Length, `/streamed` sends one in pieces without it.
 *
 * @return array{0: string, 1: resource}  its base URL, and the process to stop
 */
function localServer(int $bytes): array
{
    $root = sys_get_temp_dir() . '/companies-http-test-' . bin2hex(random_bytes(4));
    mkdir($root);
    file_put_contents("{$root}/router.php", '<?php
        $bytes = ' . $bytes . ';
        if (str_starts_with($_SERVER["REQUEST_URI"], "/announced")) { header("Content-Length: " . $bytes); echo str_repeat("a", $bytes); return true; }
        for ($sent = 0; $sent < $bytes; $sent += 65536) { echo str_repeat("a", min(65536, $bytes - $sent)); flush(); }
        return true;');

    $port = 20000 + random_int(0, 9999);
    $process = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", "{$root}/router.php"], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);

    for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
        usleep(100_000);
    }

    return ["http://127.0.0.1:{$port}", $process];
}

it('stops a download that grows past the largest allowed, announced or not', function (): void {
    // The suite allows 1 MiB; the server sends 3 MiB.
    config(['companies.http.allowed_hosts' => '127.0.0.1']);
    app()->forgetInstance(Kern\Companies\Config\CompaniesConfig::class);
    app()->forgetInstance(HttpFetcher::class);
    [$base, $server] = localServer(3 * 1048576);
    $path = tempnam(sys_get_temp_dir(), 'cmp');

    try {
        foreach (['/announced', '/streamed'] as $route) {
            expect(fn () => app(HttpFetcher::class)->download($base . $route, $path))
                ->toThrow(Kern\Companies\Http\DownloadTooLarge::class, 'larger than 1048576 bytes');

            // Stopped as it arrived: never the whole file on disk.
            expect(filesize($path))->toBeLessThan(3 * 1048576);
        }
    } finally {
        proc_terminate($server);
        @unlink($path);
    }
});

it('downloads a file within the largest allowed', function (): void {
    config(['companies.http.allowed_hosts' => '127.0.0.1']);
    app()->forgetInstance(Kern\Companies\Config\CompaniesConfig::class);
    app()->forgetInstance(HttpFetcher::class);
    [$base, $server] = localServer(512 * 1024);
    $path = tempnam(sys_get_temp_dir(), 'cmp');

    try {
        expect(app(HttpFetcher::class)->download($base . '/streamed', $path)->successful())->toBeTrue()
            ->and(filesize($path))->toBe(512 * 1024);
    } finally {
        proc_terminate($server);
        @unlink($path);
    }
});
