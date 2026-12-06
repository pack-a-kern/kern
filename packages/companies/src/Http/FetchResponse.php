<?php

declare(strict_types=1);

namespace Kern\Companies\Http;

use JsonException;

/**
 * What a fetch answered, as the source sent it — the bytes, the status and where it landed after any
 * redirect. Kept free of any HTTP client's type so the contract does not leak one binding's classes.
 */
final readonly class FetchResponse
{
    /**
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public int $status,
        public string $body,
        public array $headers = [],
        public string $effectiveUrl = '',
    ) {
    }

    public function successful(): bool
    {
        return $this->status >= 200 && $this->status < 300;
    }

    /**
     * The body decoded as JSON, as an array — empty when the JSON is a bare value (a number, a string, null).
     *
     * @return array<mixed>
     *
     * @throws JsonException when the body is not the JSON the caller expected.
     */
    public function json(): array
    {
        $decoded = json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);

        return is_array($decoded) ? $decoded : [];
    }
}
