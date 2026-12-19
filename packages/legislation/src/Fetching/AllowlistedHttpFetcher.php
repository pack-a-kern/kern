<?php

declare(strict_types=1);

namespace Kern\Legislation\Fetching;

use Illuminate\Http\Client\Factory as HttpFactory;
use Kern\Legislation\Config\OfficialSourceRegistry;
use Kern\Legislation\DataTransferObjects\SourceDefinition;
use Kern\Legislation\Exceptions\SourceDisabledException;
use Kern\Legislation\Fetching\Exceptions\FetchSizeExceededException;
use Kern\Legislation\Fetching\Exceptions\HostNotAllowedException;
use Kern\Legislation\Fetching\Exceptions\TooManyRedirectsException;
use Kern\Legislation\Fetching\Exceptions\UnexpectedStatusException;
use RuntimeException;

/**
 * The single place this application makes an outbound HTTP request to an official source
 * (`BLUEPRINT.md` §4.1 SSRF control, §7.2/§9 fetcher). Every host — the URL a caller supplies, and
 * every redirect target along the way — is checked against that source's
 * `config/sources.php` allowlist before a request is made to it. A redirect to a host off the
 * allowlist is refused, never silently followed.
 *
 * Constructor-injects `Illuminate\Http\Client\Factory` (not the `Http` facade), matching the
 * precedent `docs/handoff/005-crypto-core.md` set for `OpenBaoTransitKeyManagementService` — a
 * plain instance is directly testable, and `Http::fake()` still works when this class is resolved
 * through the container (the facade swaps the same underlying singleton).
 *
 * The direct way a page is read ({@see PageFetcher}); {@see SourcePageFetcher} chooses it for a source
 * unless the settings send that source's pages through the browser worker. A SOAP call is always this
 * way ({@see self::post()}).
 */
final readonly class AllowlistedHttpFetcher implements PageFetcher
{
    private const array REDIRECT_STATUSES = [301, 302, 303, 307, 308];

    public function __construct(
        private HttpFactory $http,
        private OfficialSourceRegistry $registry,
        private int $maxRedirects,
        private int $maxResponseBytes,
        private int $timeoutSeconds,
    ) {
    }

    /**
     * @param  array<string, string>  $headers  a caller's own — an API's `Accept`, its key — sent on every hop
     *                                          to the host first asked, and on none past it: a redirect to
     *                                          another allowed host, an image server, never receives a key;
     *                                          the source's identity and the host are never replaced by one,
     *                                          however a caller spells them
     */
    public function fetch(string $sourceCode, string $url, array $headers = []): FetchedDocument
    {
        $headers = array_filter($headers, static fn (string $name): bool => ! in_array(strtolower($name), ['user-agent', 'host'], true), ARRAY_FILTER_USE_KEY);

        $definition = $this->registry->find($sourceCode);

        if (! $definition->enabled) {
            throw SourceDisabledException::forCode($sourceCode);
        }

        $currentUrl = $url;
        $hopsRemaining = $this->maxRedirects;
        $firstHost = self::hostOf($url);

        while (true) {
            $this->assertAllowedUrl($definition, $currentUrl);

            $response = $this->http
                ->withHeaders([
                    'Accept' => 'application/xml, text/xml;q=0.9, */*;q=0.5',
                    ...(self::hostOf($currentUrl) === $firstHost ? $headers : []),
                    'User-Agent' => $definition->userAgent,
                ])
                ->timeout($definition->timeoutSeconds ?? $this->timeoutSeconds)
                ->withOptions([
                    'allow_redirects' => false,
                    // Only for a source that declares its own groups — see `tls_curves` in
                    // config/sources.php for the server that needs it and why.
                    ...($definition->tlsCurves === null ? [] : ['curl' => [CURLOPT_SSL_EC_CURVES => $definition->tlsCurves]]),
                ])
                ->get($currentUrl);

            if (in_array($response->status(), self::REDIRECT_STATUSES, true)) {
                if ($hopsRemaining <= 0) {
                    throw TooManyRedirectsException::forUrl($url);
                }

                $currentUrl = $this->resolveRedirectTarget($currentUrl, $response->header('Location'));
                $hopsRemaining--;

                continue;
            }

            if (! $response->successful()) {
                throw UnexpectedStatusException::forUrl($currentUrl, $response->status());
            }

            $this->assertDeclaredSizeWithinLimit($currentUrl, $response->header('Content-Length'));

            $body = $response->body();
            $this->assertActualSizeWithinLimit($currentUrl, strlen($body));

            return new FetchedDocument(
                body: $body,
                contentType: $response->header('Content-Type'),
                finalUrl: $currentUrl,
                statusCode: $response->status(),
            );
        }
    }

    /**
     * One POST to an allowlisted address — a SOAP call — held to the same host, size and status
     * checks as a download.
     *
     * A redirect is not followed. A web service that answers a POST with one is not answering, and
     * re-sending the body to wherever it points is exactly what the allowlist exists to prevent.
     *
     * @param  array<string, string>  $headers
     */
    public function post(string $sourceCode, string $url, string $body, array $headers): FetchedDocument
    {
        $definition = $this->registry->find($sourceCode);

        if (! $definition->enabled) {
            throw SourceDisabledException::forCode($sourceCode);
        }

        $this->assertAllowedUrl($definition, $url);

        $response = $this->http
            ->withHeaders(['User-Agent' => $definition->userAgent, ...$headers])
            ->timeout($definition->timeoutSeconds ?? $this->timeoutSeconds)
            ->withOptions([
                'allow_redirects' => false,
                ...($definition->tlsCurves === null ? [] : ['curl' => [CURLOPT_SSL_EC_CURVES => $definition->tlsCurves]]),
            ])
            ->withBody($body, $headers['Content-Type'] ?? 'application/octet-stream')
            ->post($url);

        if (! $response->successful()) {
            throw UnexpectedStatusException::forUrl($url, $response->status());
        }

        $this->assertDeclaredSizeWithinLimit($url, $response->header('Content-Length'));

        $answer = $response->body();
        $this->assertActualSizeWithinLimit($url, strlen($answer));

        return new FetchedDocument(
            body: $answer,
            contentType: $response->header('Content-Type'),
            finalUrl: $url,
            statusCode: $response->status(),
        );
    }

    private function assertAllowedUrl(SourceDefinition $definition, string $url): void
    {
        if (! $definition->allowsUrl($url)) {
            throw HostNotAllowedException::forUrl($url);
        }
    }

    /**
     * `Location` may legally be relative (RFC 7231 §7.1.2). Only an absolute `https://` URL or a
     * root-relative path against the current URL's own scheme+host is resolved — anything else is
     * rejected rather than guessed at, since a same-host relative redirect is the only relative
     * form BNR/ANAF/legislatie.just.ro would plausibly ever send.
     */
    private function resolveRedirectTarget(string $currentUrl, ?string $location): string
    {
        if ($location === null || $location === '') {
            throw new RuntimeException(sprintf('Redirect response from "%s" carried no Location header.', $currentUrl));
        }

        if (str_starts_with($location, 'https://') || str_starts_with($location, 'http://')) {
            return $location;
        }

        if (str_starts_with($location, '/')) {
            $scheme = parse_url($currentUrl, PHP_URL_SCHEME);
            $host = parse_url($currentUrl, PHP_URL_HOST);

            if (! is_string($scheme) || ! is_string($host)) {
                throw new RuntimeException(sprintf('Cannot resolve relative redirect "%s" against "%s".', $location, $currentUrl));
            }

            return sprintf('%s://%s%s', $scheme, $host, $location);
        }

        throw new RuntimeException(sprintf('Unsupported relative redirect target "%s" from "%s".', $location, $currentUrl));
    }

    private function assertDeclaredSizeWithinLimit(string $url, ?string $contentLength): void
    {
        if ($contentLength === null || ! ctype_digit($contentLength)) {
            return;
        }

        if ((int) $contentLength > $this->maxResponseBytes) {
            throw FetchSizeExceededException::forUrl($url, $this->maxResponseBytes);
        }
    }

    private function assertActualSizeWithinLimit(string $url, int $actualBytes): void
    {
        if ($actualBytes > $this->maxResponseBytes) {
            throw FetchSizeExceededException::forUrl($url, $this->maxResponseBytes);
        }
    }

    private static function hostOf(string $url): string
    {
        return strtolower((string) parse_url($url, PHP_URL_HOST));
    }
}
