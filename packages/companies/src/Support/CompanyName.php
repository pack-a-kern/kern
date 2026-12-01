<?php

declare(strict_types=1);

namespace Kern\Companies\Support;

/**
 * A company name reduced to a form that matches across how the registers write it — diacritics dropped,
 * upper-cased, the legal form and a "societatea" prefix removed, spacing collapsed. The courts' portal
 * carries no CUI, so this is how a case's party is matched to a company: "SOCIETATEA EXEMPLU HERĂSTRĂU
 * SRL", "EXEMPLU HERASTRAU S.R.L." and "Exemplu Herastrau srl" all reduce to "EXEMPLU HERASTRAU".
 */
final class CompanyName
{
    /** @var array<string, string> */
    private const DIACRITICS = [
        'ă' => 'a', 'â' => 'a', 'î' => 'i', 'ș' => 's', 'ş' => 's', 'ț' => 't', 'ţ' => 't',
        'Ă' => 'A', 'Â' => 'A', 'Î' => 'I', 'Ș' => 'S', 'Ş' => 'S', 'Ț' => 'T', 'Ţ' => 'T',
    ];

    /** Legal-form and prefix tokens dropped, so a name matches whether or not they are written. */
    private const NOISE = ['SOCIETATEA', 'SC', 'SRL', 'SRLD', 'SA', 'SCA', 'SNC', 'SCS', 'PFA'];

    public static function normalize(string $name): string
    {
        $name = strtr($name, self::DIACRITICS);
        $name = mb_strtoupper($name);
        // Drop dots so "S.R.L." becomes the token "SRL" before other punctuation becomes a separator.
        $name = str_replace('.', '', $name);
        $name = (string) preg_replace('/[^A-Z0-9]+/', ' ', $name);

        $tokens = array_values(array_filter(
            explode(' ', $name),
            static fn (string $token): bool => $token !== '' && ! in_array($token, self::NOISE, true),
        ));

        return implode(' ', $tokens);
    }
}
