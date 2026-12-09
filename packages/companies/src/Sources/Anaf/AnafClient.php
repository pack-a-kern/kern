<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Anaf;

use Kern\Companies\Config\AnafConfig;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Http\FetchResponse;

/**
 * The call to ANAF's v9 VAT web service: a batch of {cui, date} pairs, answered with the standing of each
 * at that date. Everything leaves through the {@see HttpFetcher}, so the host is allow-listed.
 */
final readonly class AnafClient
{
    public function __construct(
        private HttpFetcher $fetcher,
        private AnafConfig $config,
        private AnafPace $pace,
    ) {
    }

    /**
     * @param  list<string>  $cuis  at most the configured batch size
     */
    public function tva(array $cuis, string $referenceDate, ?int $waitSeconds = null): FetchResponse
    {
        $payload = array_map(
            static fn (string $cui): array => ['cui' => (int) $cui, 'data' => $referenceDate],
            $cuis,
        );

        // Every request to ANAF goes through here, so this is where its turn is awaited.
        $this->pace->await($waitSeconds);

        return $this->fetcher->post(
            $this->config->tvaUrl,
            json_encode($payload, JSON_THROW_ON_ERROR),
            ['Content-Type' => 'application/json', 'Accept' => 'application/json'],
        );
    }
}
