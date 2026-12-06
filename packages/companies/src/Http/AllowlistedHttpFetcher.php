<?php

declare(strict_types=1);

namespace Kern\Companies\Http;

use Closure;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Kern\Companies\Contracts\HttpFetcher;
use Throwable;

/**
 * The standalone binding of {@see HttpFetcher}: the framework's HTTP client, held to an allow-list of
 * hosts and the configured user agent and timeout.
 *
 * Every address is checked before a request goes to it — including each address a redirect points to. The
 * client never follows a redirect itself: it would send the request first and leave only the landing address
 * to be checked afterwards, too late, so a trusted host redirecting to an internal one (the cache, the object
 * store) would have made the request on its behalf. Here a redirect is read, its target resolved and checked,
 * and only then followed — at most `$maxRedirects` times, never from https down to http. A POST follows none:
 * re-sending a body elsewhere, or turning it into a GET, is never what a caller meant, so the redirect is
 * answered as it is and fails the caller's success check.
 *
 * A host is allowed when it is on the list or under a listed domain; an IP address only when that exact
 * address is listed, never as "under" one. A download stops at `$maxDownloadBytes`.
 *
 * Embedded, an installation may bind {@see HttpFetcher} to its own fetcher instead; this package's code
 * never depends on which.
 */
final readonly class AllowlistedHttpFetcher implements HttpFetcher
{
    /**
     * @param  list<string>  $allowedHosts
     */
    public function __construct(
        private Factory $http,
        private array $allowedHosts,
        private string $userAgent,
        private int $timeoutSeconds,
        private int $downloadTimeoutSeconds,
        private int $maxRedirects,
        private int $maxDownloadBytes,
    ) {
    }

    public function get(string $url, array $headers = []): FetchResponse
    {
        [$response, $landed] = $this->follow($url, fn (string $hop): Response => $this->request($headers)->get($hop));

        return $this->answer($response, $landed, $response->body());
    }

    public function post(string $url, string $body, array $headers = []): FetchResponse
    {
        $this->guard($url);

        $contentType = $headers['Content-Type'] ?? 'application/octet-stream';
        unset($headers['Content-Type']);

        return $this->answer($this->request($headers)->withBody($body, $contentType)->post($url), $url, null);
    }

    public function download(string $url, string $destPath, array $headers = []): FetchResponse
    {
        // Stopped as soon as the file is announced, or grows, past the largest allowed — the transfer itself
        // aborts, so the disk never holds more than that. The client reports the abort as its own failure;
        // the flag says it was this.
        $limit = $this->maxDownloadBytes;
        $tooLarge = false;
        $progress = static function (int $expected, int $received) use ($limit, &$tooLarge): void {
            if ($expected > $limit || $received > $limit) {
                $tooLarge = true;

                throw new DownloadTooLarge('over the limit');
            }
        };

        // sink streams the response body to the file as it arrives; the bytes never pass through a PHP string.
        // A whole file gets the download budget; reaching the host still gets the request timeout. Each hop
        // writes the file afresh, so it ends holding the final answer's body.
        try {
            [$response, $landed] = $this->follow($url, fn (string $hop): Response => $this->request($headers)
                ->connectTimeout($this->timeoutSeconds)
                ->timeout($this->downloadTimeoutSeconds)
                ->withOptions(['progress' => $progress])
                ->sink($destPath)
                ->get($hop));
        } catch (Throwable $e) {
            throw $tooLarge ? DownloadTooLarge::over($url, $limit) : $e;
        }

        // A server that sent more than it announced, with no progress report to catch it: checked once more.
        if (is_file($destPath) && filesize($destPath) > $limit) {
            throw DownloadTooLarge::over($url, $limit);
        }

        return $this->answer($response, $landed, '');
    }

    /**
     * Send to `$url`, and while the answer is a redirect, check where it points and send there — each address
     * checked before anything is sent to it.
     *
     * @param  Closure(string): Response  $send
     * @return array{0: Response, 1: string}  the final answer, and the address it came from
     */
    private function follow(string $url, Closure $send): array
    {
        for ($hops = 0; ; $hops++) {
            $this->guard($url);
            $response = $send($url);

            if (! $response->redirect()) {
                return [$response, $url];
            }

            if ($hops >= $this->maxRedirects) {
                throw DestinationNotAllowed::tooManyRedirects($url, $this->maxRedirects);
            }

            $location = $response->header('Location');

            if ($location === '') {
                return [$response, $url];
            }

            $next = (string) UriResolver::resolve(new Uri($url), new Uri($location));

            if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https'
                && strtolower((string) parse_url($next, PHP_URL_SCHEME)) !== 'https') {
                throw DestinationNotAllowed::downgrade($url, $next);
            }

            $url = $next;
        }
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function request(array $headers): PendingRequest
    {
        return $this->http
            ->withHeaders(['User-Agent' => $this->userAgent, ...$headers])
            ->withOptions(['allow_redirects' => false])
            ->timeout($this->timeoutSeconds);
    }

    private function answer(Response $response, string $landed, ?string $body): FetchResponse
    {
        /** @var array<string, string> $headers */
        $headers = array_map(static fn (array $values): string => $values[0] ?? '', $response->headers());

        return new FetchResponse($response->status(), $body ?? $response->body(), $headers, $landed);
    }

    private function guard(string $url): void
    {
        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            throw DestinationNotAllowed::malformed($url);
        }

        if (! $this->isAllowed(strtolower(trim($host, '[]')))) {
            throw DestinationNotAllowed::host($host);
        }
    }

    private function isAllowed(string $host): bool
    {
        $isAddress = filter_var($host, FILTER_VALIDATE_IP) !== false;

        foreach ($this->allowedHosts as $allowed) {
            if ($host === $allowed || (! $isAddress && str_ends_with($host, '.' . $allowed))) {
                return true;
            }
        }

        return false;
    }
}
