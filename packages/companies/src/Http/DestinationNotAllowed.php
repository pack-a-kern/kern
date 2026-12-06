<?php

declare(strict_types=1);

namespace Kern\Companies\Http;

use RuntimeException;

/**
 * A fetch was asked for a host the allow-list does not name. Thrown before the request leaves, so a
 * mistyped or redirected address never reaches the network.
 */
final class DestinationNotAllowed extends RuntimeException
{
    public static function host(string $host): self
    {
        return new self("The host {$host} is not on this package's allow-list (COMPANIES_HTTP_ALLOWED_HOSTS).");
    }

    public static function malformed(string $url): self
    {
        return new self("The URL {$url} has no host to check against the allow-list.");
    }

    public static function tooManyRedirects(string $url, int $limit): self
    {
        return new self("{$url} redirects again after {$limit} redirects (COMPANIES_HTTP_MAX_REDIRECTS); not followed.");
    }

    public static function downgrade(string $from, string $to): self
    {
        return new self("{$from} redirects to {$to}, from https down to plain http; not followed.");
    }
}
