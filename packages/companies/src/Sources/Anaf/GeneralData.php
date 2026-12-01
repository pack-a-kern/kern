<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Anaf;

use Illuminate\Support\Arr;
use Kern\Companies\Enums\CompanyStatus;

/**
 * The identity ANAF returns beside the tax standing, in `date_generale`: the name, the registration number,
 * the principal activity code and the registration state. ANAF is the source of the principal CAEN (ONRC's
 * open data lists only authorised activities, not which is principal), and — for an installation that holds
 * no bulk ONRC import — it is also how a company first enters the record, on the day someone looks at it.
 * The field paths are confirmed against a live v9 response, read defensively through this one place.
 */
final readonly class GeneralData
{
    public function __construct(
        public string $cui,
        public ?string $name,
        public ?string $regCom,
        public ?string $caenCode,
        public CompanyStatus $status,
    ) {
    }

    /**
     * @param  array<string, mixed>  $found
     */
    public static function fromFound(array $found): self
    {
        return new self(
            cui: (string) Arr::get($found, 'date_generale.cui', ''),
            name: self::text(Arr::get($found, 'date_generale.denumire')),
            regCom: self::text(Arr::get($found, 'date_generale.nrRegCom')),
            caenCode: self::text(Arr::get($found, 'date_generale.cod_CAEN')),
            status: self::status((string) Arr::get($found, 'date_generale.stare_inregistrare', '')),
        );
    }

    private static function status(string $state): CompanyStatus
    {
        $text = mb_strtolower($state);

        return match (true) {
            $text === '' => CompanyStatus::Unknown,
            str_contains($text, 'radiat') => CompanyStatus::Radiated,
            str_contains($text, 'insolven'), str_contains($text, 'faliment') => CompanyStatus::Insolvent,
            str_contains($text, 'dizolv') => CompanyStatus::Dissolving,
            str_contains($text, 'suspend'), str_contains($text, 'inactiv') => CompanyStatus::Suspended,
            str_contains($text, 'inregistrat'), str_contains($text, 'înregistrat') => CompanyStatus::Active,
            default => CompanyStatus::Unknown,
        };
    }

    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
