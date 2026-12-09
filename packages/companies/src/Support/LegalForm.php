<?php

declare(strict_types=1);

namespace Kern\Companies\Support;

/**
 * Whether a company may be a person trading in their own name. Their registered office is usually their home and
 * their name is a person's, so neither is given out: no address, no neighbours at the address, no court-case
 * lookup by their name.
 *
 * It fails safe: only ONRC's forms of a legal person count as not personal ({@see CORPORATE}); a sole trader's
 * form, none, a placeholder ("N/A") or any form not listed reads as personal.
 */
final class LegalForm
{
    /** ONRC's legal forms of a person trading in their own name (for reference; anything not CORPORATE is read so). */
    public const PERSONAL = ['PFA', 'II', 'IF', 'PF', 'AF'];

    /** ONRC's forms of a legal person: companies, cooperatives, autonomous and research bodies, economic groupings. */
    public const CORPORATE = [
        'SRL', 'SA', 'SNC', 'SCS', 'SCA', 'SE', 'SCE', 'RA', 'CA', 'SC', 'GIE', 'GEIE', 'INCD',
        'OC', 'OC1', 'OC2', 'OC3', 'OC4', 'OC5', 'OC6', 'OC7', 'OCC', 'OCM', 'OCR',
    ];

    /**
     * Markers a name carries when it is a person's business: "PFA", "I.I.", "persoană fizică autorizată",
     * "întreprindere individuală/familială", "cabinet individual".
     */
    private const PERSON_NAME = '/(?<![\p{L}\p{N}])(P\.?\s?F\.?\s?A\.?|I\.\s?I\.?|I\.\s?F\.?)(?![\p{L}\p{N}])|persoan[aă]\s+fizic|[iî]ntreprindere\s+(individual|familial)|cabinet\s+individual/iu';

    /** Whether the form may be a sole trader's: anything but a known form of a legal person. */
    public static function isPersonal(?string $form): bool
    {
        return ! in_array(self::normalize($form), self::CORPORATE, true);
    }

    /** Whether a name reads as a person's business — for a record that gives no legal form (ANAF's payers). */
    public static function isPersonName(string $name): bool
    {
        return preg_match(self::PERSON_NAME, $name) === 1;
    }

    /** The form as compared: upper case, without surrounding spaces of any kind (a no-break space too). */
    public static function normalize(?string $form): string
    {
        return mb_strtoupper(preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $form ?? '') ?? '');
    }
}
