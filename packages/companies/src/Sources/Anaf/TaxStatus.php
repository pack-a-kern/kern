<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Anaf;

use Illuminate\Support\Arr;
use Kern\Companies\Support\Value;

/**
 * One company's tax standing, reduced from a `found` entry of ANAF's v9 VAT web service to the flags the
 * record keeps. The field paths below are confirmed against a live v9 response (CUI 43314643, 2026-12-01);
 * they are still read defensively through this one place, so if ANAF renames a field only this parser
 * changes — nothing downstream does.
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
        public ?string $efacturaSince,
    ) {
    }

    /**
     * @param  array<mixed>  $found  ANAF's decoded entry
     */
    public static function fromFound(array $found): self
    {
        return new self(
            cui: Value::text(Arr::get($found, 'date_generale.cui')),
            vatPayer: (bool) Arr::get($found, 'inregistrare_scop_Tva.scpTVA', false),
            vatSince: self::lastVatStart(Arr::get($found, 'inregistrare_scop_Tva.perioade_TVA')),
            cashVat: (bool) Arr::get($found, 'inregistrare_RTVAI.statusTvaIncasare', false),
            splitVat: (bool) Arr::get($found, 'inregistrare_SplitTVA.statusSplitTVA', false),
            inactive: (bool) Arr::get($found, 'stare_inactiv.statusInactivi', false),
            inactiveSince: self::date(Arr::get($found, 'stare_inactiv.dataInactivare')),
            reactivatedAt: self::date(Arr::get($found, 'stare_inactiv.dataReactivare')),
            efactura: (bool) Arr::get($found, 'date_generale.statusRO_e_Factura', false),
            efacturaSince: self::date(Arr::get($found, 'date_generale.data_inreg_Reg_RO_e_Factura')),
        );
    }

    private static function lastVatStart(mixed $periods): ?string
    {
        if (! is_array($periods) || $periods === []) {
            return null;
        }

        $last = end($periods);

        return is_array($last) ? self::date($last['data_inceput_ScpTVA'] ?? null) : null;
    }

    private static function date(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
