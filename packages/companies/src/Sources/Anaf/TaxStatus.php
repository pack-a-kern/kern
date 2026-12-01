<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Anaf;

use Illuminate\Support\Arr;

/**
 * One company's tax standing, reduced from a `found` entry of ANAF's v9 VAT web service to the flags the
 * record keeps. The field paths below are ANAF's documented v9 shape; they are read defensively through
 * one place, so if ANAF renames a field only this parser changes.
 *
 * Note: the live v9 response could not be reached from the build environment; confirm these paths against
 * a real answer when the source is first wired, and adjust here alone.
 */
final readonly class TaxStatus
{
    public function __construct(
        public string $cui,
        public bool $vatPayer,
        public ?string $vatSince,
        public bool $cashVat,
        public bool $splitVat,
        public bool $inactive,
        public ?string $inactiveSince,
        public ?string $reactivatedAt,
        public bool $efactura,
    ) {
    }

    /**
     * @param  array<string, mixed>  $found
     */
    public static function fromFound(array $found): self
    {
        return new self(
            cui: (string) Arr::get($found, 'date_generale.cui', ''),
            vatPayer: (bool) Arr::get($found, 'inregistrare_scop_Tva.scpTVA', false),
            vatSince: self::lastVatStart(Arr::get($found, 'inregistrare_scop_Tva.perioade_TVA')),
            cashVat: (bool) Arr::get($found, 'inregistrare_RTVAI.statusTvaIncasare', false),
            splitVat: (bool) Arr::get($found, 'inregistrare_SplitTVA.statusSplitTVA', false),
            inactive: (bool) Arr::get($found, 'stare_inactiv.statusInactivi', false),
            inactiveSince: self::date(Arr::get($found, 'stare_inactiv.dataInactivare')),
            reactivatedAt: self::date(Arr::get($found, 'stare_inactiv.dataReactivare')),
            efactura: (bool) Arr::get($found, 'date_generale.statusRO_e_Factura', false),
        );
    }

    private static function lastVatStart(mixed $periods): ?string
    {
        if (! is_array($periods) || $periods === []) {
            return null;
        }

        /** @var array<string, mixed> $last */
        $last = end($periods);

        return is_array($last) ? self::date($last['data_inceput_ScpTVA'] ?? null) : null;
    }

    private static function date(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
