<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Anaf;

use Illuminate\Support\Arr;
use Kern\Companies\Enums\CompanyStatus;
use Kern\Companies\Support\RegisterField;
use Kern\Companies\Support\Value;

/**
 * The identity ANAF returns beside the tax standing: from `date_generale` the name, the registration number,
 * the principal activity code and the registration state, and from `adresa_sediu_social` the registered office. ANAF is the source of the principal CAEN (ONRC's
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
        public ?string $countyName,
        public ?string $localityName,
        public ?string $address,
        public ?string $postalCode,
    ) {
    }

    /**
     * The registered office is read from `adresa_sediu_social`, the structured address — and only for a legal
     * person (`forma_organizare` "PERSOANA JURIDICA"): a sole trader's office is usually their home, so it is
     * personal data and never kept. The telephone and fax are never read for anyone.
     *
     * @param  array<mixed>  $found  ANAF's decoded entry
     */
    public static function fromFound(array $found): self
    {
        $legalPerson = str_contains(mb_strtolower(Value::text(Arr::get($found, 'date_generale.forma_organizare'))), 'juridic');
        $office = Arr::get($found, 'adresa_sediu_social');
        $office = $legalPerson && is_array($office) ? $office : [];
        $number = RegisterField::text($office['snumar_Strada'] ?? null, 32);

        return new self(
            cui: Value::text(Arr::get($found, 'date_generale.cui')),
            name: RegisterField::text(Arr::get($found, 'date_generale.denumire'), 255),
            regCom: RegisterField::text(Arr::get($found, 'date_generale.nrRegCom'), 24),
            caenCode: RegisterField::text(Arr::get($found, 'date_generale.cod_CAEN'), 8),
            status: CompanyStatus::fromRegisterWord(Value::text(Arr::get($found, 'date_generale.stare_inregistrare'))),
            countyName: RegisterField::text($office['sdenumire_Judet'] ?? null, 64),
            localityName: RegisterField::text($office['sdenumire_Localitate'] ?? null, 120),
            address: RegisterField::text(implode(', ', array_filter([
                RegisterField::text($office['sdenumire_Strada'] ?? null, 255),
                $number === null ? null : "nr. {$number}",
                RegisterField::text($office['sdetalii_Adresa'] ?? null, 255),
            ])), 255),
            postalCode: RegisterField::postalCode($office['scod_Postal'] ?? null),
        );
    }
}
