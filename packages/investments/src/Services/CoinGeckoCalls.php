<?php

declare(strict_types=1);

namespace Kern\Investments\Services;

use Illuminate\Support\Sleep;
use Kern\Investments\Config\CoinGeckoSource;
use Kern\Investments\Config\InvestmentsConfig;
use Kern\Legislation\DataTransferObjects\IngestedSourceDocument;
use Kern\Legislation\Fetching\AllowlistedHttpFetcher;
use Kern\Legislation\Services\SourceIngestionService;

/**
 * Every call this package makes to CoinGecko: on its allowlisted host, with the Demo key as a header when
 * there is one, and a price's answer kept as evidence (ADR 0025 §3) under the address that asked for it —
 * an address that never holds the key.
 *
 * Directly, never through the browser worker: an API answers a plain request, and its pages are not ones a
 * person opens.
 */
final readonly class CoinGeckoCalls
{
    public function __construct(
        private InvestmentsConfig $config,
        private AllowlistedHttpFetcher $fetcher,
        private SourceIngestionService $ingestion,
    ) {
    }

    /**
     * An answer that prices coins, kept: a price written from it names it as its evidence.
     *
     * @param array<string, string|int> $query
     */
    public function kept(string $path, array $query, string $documentType, string $identifier): IngestedSourceDocument
    {
        $source = $this->config->coingecko;
        $url = $source->url($path, $query);

        return $this->ingestion->keep(CoinGeckoSource::CODE, $url, $this->fetcher->fetch(CoinGeckoSource::CODE, $url, $source->headers()), $documentType, $identifier);
    }

    /**
     * An answer read and let go: a search's names, which price nothing.
     *
     * @param array<string, string|int> $query
     */
    public function read(string $path, array $query): string
    {
        $source = $this->config->coingecko;

        return $this->fetcher->fetch(CoinGeckoSource::CODE, $source->url($path, $query), $source->headers())->body;
    }

    /** The pause between two calls of one run, so a keyless one stays within its share of the budget. */
    public function pause(): void
    {
        Sleep::for($this->config->coingecko->spacingSeconds)->seconds();
    }
}
