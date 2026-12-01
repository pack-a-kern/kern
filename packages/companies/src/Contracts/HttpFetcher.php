<?php

declare(strict_types=1);

namespace Kern\Companies\Contracts;

use Kern\Companies\Http\FetchResponse;

/**
 * The one way out of the package to a source (ADR 0032). Every source adapter fetches through this and
 * never touches an HTTP client directly, so the host it may reach is enforced in one place and the
 * binding — the package's own allow-listed client standalone, or the installation's fetcher embedded —
 * is chosen from outside.
 *
 * An implementation refuses a destination its allow-list does not name, with
 * {@see \Kern\Companies\Http\DestinationNotAllowed}, before any request leaves.
 */
interface HttpFetcher
{
    /**
     * @param  array<string, string>  $headers
     */
    public function get(string $url, array $headers = []): FetchResponse;

    /**
     * POST a body already encoded by the caller — JSON for the register APIs, XML for the courts' SOAP.
     *
     * @param  array<string, string>  $headers
     */
    public function post(string $url, string $body, array $headers = []): FetchResponse;

    /**
     * GET a resource straight to a local file, so a large bulk dump streams to disk and is never held whole
     * in memory. The returned {@see FetchResponse} carries the status, headers and landing URL; its body is
     * empty — the bytes are at `$destPath`. The destination host is enforced the same as any other fetch.
     *
     * @param  array<string, string>  $headers
     */
    public function download(string $url, string $destPath, array $headers = []): FetchResponse;
}
