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
        $loaded = $document->loadXML(self::withoutForbiddenCharacters($xml));
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            return [];
        }

        $cases = [];

        foreach ($document->getElementsByTagName('Dosar') as $dosar) {
            $number = self::child($dosar, 'numar');
            if ($number === null) {
                continue;
            }

            $parties = self::partiesOf($dosar);
            // The portal matches a name anywhere in a party's: "HIGH FIVE" also brings "DUMAX HIGH FIVE SRL"'s
            // cases. A case is the company's only when one of its parties is the company itself.
            $party = self::partyOf($parties, $normalizedCompanyName);
            if ($party === null) {
                continue;
            }

            $cases[] = new CaseRecord(
                caseNumber: $number,
                institution: self::child($dosar, 'institutie'),
                object: self::child($dosar, 'obiect'),
                stage: self::child($dosar, 'stadiuProcesualNume'),
                category: self::child($dosar, 'categorieCazNume'),
                caseDate: self::child($dosar, 'data'),
                modifiedAt: self::child($dosar, 'dataModificare'),
                partyCount: count($parties),
                companyRole: $party['role'],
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
     * The party that is the company — its name, normalised, the company's — or null when none is.
     *
     * @param  list<array{name: string, role: string|null}>  $parties
     * @return array{name: string, role: string|null}|null
     */
    private static function partyOf(array $parties, string $normalizedCompanyName): ?array
    {
        if ($normalizedCompanyName === '') {
            return null;
        }

        foreach ($parties as $party) {
            if (CompanyName::normalize($party['name']) === $normalizedCompanyName) {
                return $party;
            }
        }

        return null;
    }

    /**
     * The portal escapes control characters XML 1.0 forbids (`&#0;`, `&#x1F;`) into its answer, and one such
     * reference fails the whole document — every case lost to a character that carries nothing. They go.
     */
    private static function withoutForbiddenCharacters(string $xml): string
    {
        return preg_replace('/&#(?:x0*(?:[0-8bcef]|1[0-9a-f])|0*(?:[0-8]|1[124-9]|2[0-9]|3[01]));/i', '', $xml) ?? $xml;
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
