<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Portal;

use Kern\Companies\Config\PortalConfig;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Http\FetchResponse;

/**
 * The one call to the courts' portal the record makes: `CautareDosare` by party name, across all courts
 * and dates. SOAP 1.1 over the {@see HttpFetcher}, so the host is allow-listed. The party name is escaped
 * into the envelope, so a name carrying a bracket cannot break or inject XML.
 */
final readonly class PortalClient
{
    private const NAMESPACE = 'portalquery.just.ro';

    public function __construct(
        private HttpFetcher $fetcher,
        private PortalConfig $config,
    ) {
    }

    public function searchByParty(string $partyName): FetchResponse
    {
        $name = htmlspecialchars($partyName, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        $envelope = '<?xml version="1.0" encoding="utf-8"?>'
            . '<soap:Envelope xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"'
            . ' xmlns:xsd="http://www.w3.org/2001/XMLSchema"'
            . ' xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">'
            . '<soap:Body>'
            . '<CautareDosare xmlns="' . self::NAMESPACE . '">'
            . '<numeParte>' . $name . '</numeParte>'
            . '<institutie xsi:nil="true" /><dataStart xsi:nil="true" /><dataStop xsi:nil="true" />'
            . '</CautareDosare>'
            . '</soap:Body></soap:Envelope>';

        return $this->fetcher->post($this->config->queryUrl, $envelope, [
            'Content-Type' => 'text/xml; charset=utf-8',
            'SOAPAction' => '"' . self::NAMESPACE . '/CautareDosare"',
        ]);
    }
}
