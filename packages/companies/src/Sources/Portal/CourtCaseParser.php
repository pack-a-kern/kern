<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Portal;

use DOMDocument;
use DOMElement;
use Kern\Companies\Support\CompanyName;

/**
 * Turn a `CautareDosare` SOAP answer into case records, keeping only the non-personal facts (ADR 0032).
 * Each party's name is read to decide the company's own role in the case — matched on the normalised name,
 * since the portal carries no CUI — and then discarded; the count of parties is kept, the names are not.
 *
 * Navigation is by direct child, so a scalar like `numar` is read from the case itself and never from a
 * nested structure that happens to repeat the tag.
 */
final class CourtCaseParser
{
    /**
     * @return list<CaseRecord>
     */
    public static function parse(string $xml, string $normalizedCompanyName): array
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            return [];
        }

        $cases = [];

        foreach ($document->getElementsByTagName('Dosar') as $dosar) {
            if (! $dosar instanceof DOMElement) {
                continue;
            }

            $number = self::child($dosar, 'numar');
            if ($number === null) {
                continue;
            }

            $parties = self::partiesOf($dosar);

            $cases[] = new CaseRecord(
                caseNumber: $number,
                institution: self::child($dosar, 'institutie'),
                object: self::child($dosar, 'obiect'),
                stage: self::child($dosar, 'stadiuProcesualNume'),
                category: self::child($dosar, 'categorieCazNume'),
                caseDate: self::child($dosar, 'data'),
                modifiedAt: self::child($dosar, 'dataModificare'),
                partyCount: count($parties),
                companyRole: self::roleOf($parties, $normalizedCompanyName),
            );
        }

        return $cases;
    }

    /**
     * @return list<array{name: string, role: string|null}>
     */
    private static function partiesOf(DOMElement $dosar): array
    {
        $container = self::childElement($dosar, 'parti');
        if ($container === null) {
            return [];
        }

        $parties = [];
        foreach ($container->childNodes as $party) {
            if ($party instanceof DOMElement && $party->localName === 'DosarParte') {
                $parties[] = ['name' => self::child($party, 'nume') ?? '', 'role' => self::child($party, 'calitateParte')];
            }
        }

        return $parties;
    }

    /**
     * @param  list<array{name: string, role: string|null}>  $parties
     */
    private static function roleOf(array $parties, string $normalizedCompanyName): ?string
    {
        if ($normalizedCompanyName === '') {
            return null;
        }

        foreach ($parties as $party) {
            if (CompanyName::normalize($party['name']) === $normalizedCompanyName) {
                return $party['role'];
            }
        }

        return null;
    }

    private static function child(DOMElement $element, string $tag): ?string
    {
        $value = self::childElement($element, $tag)?->textContent;
        $value = $value === null ? '' : trim($value);

        return $value === '' ? null : $value;
    }

    private static function childElement(DOMElement $element, string $tag): ?DOMElement
    {
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === $tag) {
                return $child;
            }
        }

        return null;
    }
}
