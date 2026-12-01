<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\ELicitatie;

use Kern\Companies\Config\ELicitatieConfig;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Http\FetchResponse;

/**
 * The calls to SEAP/e-licitatie's public JSON API, each phrased as the site's own front-end phrases it so
 * the server answers. It knows the endpoints and bodies; it does not decide what to do with the answer.
 * Everything leaves through the {@see HttpFetcher}, so the host is allow-listed and the binding is the
 * installation's choice.
 */
final readonly class ELicitatieClient
{
    /** The Referer the API expects — protocol glue the site's own page sends, not an installation choice. */
    private const REFERER = 'https://e-licitatie.ro/pub/notices/contract-notices/list/0/0';

    public function __construct(
        private HttpFetcher $fetcher,
        private ELicitatieConfig $config,
    ) {
    }

    /**
     * One page of the direct acquisitions finalised on a given day (`YYYY-MM-DD`). The historic host
     * answers for the years before the live site's range.
     */
    public function directAcquisitions(string $day, int $pageIndex, bool $historic = false): FetchResponse
    {
        $base = $historic ? $this->config->historicBaseUrl : $this->config->baseUrl;

        $body = json_encode([
            'pageSize' => $this->config->pageSize,
            'pageIndex' => $pageIndex,
            'showOngoingDa' => false,
            'sysDirectAcquisitionStateId' => null,
            'publicationDateStart' => null,
            'publicationDateEnd' => null,
            'finalizationDateStart' => $day,
            'finalizationDateEnd' => $day,
        ], JSON_THROW_ON_ERROR);

        return $this->fetcher->post(
            rtrim($base, '/') . '/api-pub/DirectAcquisitionCommon/GetDirectAcquisitionList/',
            $body,
            ['Content-Type' => 'application/json;charset=UTF-8', 'Accept' => 'application/json', 'Referer' => self::REFERER],
        );
    }
}
