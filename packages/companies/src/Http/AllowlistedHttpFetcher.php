<?php

declare(strict_types=1);

namespace Kern\Companies\Http;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Kern\Companies\Contracts\HttpFetcher;

/**
 * The standalone binding of {@see HttpFetcher}: the framework's HTTP client, held to an allow-list of
 * hosts and the configured user agent and timeout. The host is checked before the request leaves and the
 * address it finally landed on is checked again, so a redirect cannot carry the fetch off the list.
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
    ) {
    }

    public function get(string $url, array $headers = []): FetchResponse
    {
        $this->guard($url);

        return $this->answer($this->request($headers)->get($url));
    }

    public function post(string $url, string $body, array $headers = []): FetchResponse
    {
        $this->guard($url);

        $contentType = $headers['Content-Type'] ?? 'application/octet-stream';
        unset($headers['Content-Type']);

        return $this->answer($this->request($headers)->withBody($body, $contentType)->post($url));
    }

    public function download(string $url, string $destPath, array $headers = []): FetchResponse
    {
        $this->guard($url);

        // sink streams the response body to the file as it arrives; the bytes never pass through a PHP string.
        $response = $this->request($headers)->sink($destPath)->get($url);

        $landed = (string) $response->effectiveUri();

        if ($landed !== '') {
            $this->guard($landed);
        }

        /** @var array<string, string> $responseHeaders */
        $responseHeaders = array_map(static fn (array $values): string => $values[0] ?? '', $response->headers());

        return new FetchResponse($response->status(), '', $responseHeaders, $landed);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function request(array $headers): PendingRequest
    {
        return $this->http
            ->withHeaders(['User-Agent' => $this->userAgent, ...$headers])
            ->timeout($this->timeoutSeconds);
    }

    private function answer(Response $response): FetchResponse
    {
        $landed = (string) $response->effectiveUri();

        if ($landed !== '') {
            $this->guard($landed);
        }

        /** @var array<string, string> $headers */
        $headers = array_map(static fn (array $values): string => $values[0] ?? '', $response->headers());

        return new FetchResponse($response->status(), $response->body(), $headers, $landed);
    }

    private function guard(string $url): void
    {
        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host) || $host === '') {
            throw DestinationNotAllowed::malformed($url);
        }

        if (! $this->isAllowed(strtolower($host))) {
            throw DestinationNotAllowed::host($host);
        }
    }

    private function isAllowed(string $host): bool
    {
        foreach ($this->allowedHosts as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.' . $allowed)) {
                return true;
            }
        }

        return false;
    }
}
