<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\ELicitatie;

use Kern\Companies\Support\FiscalCode;
use Kern\Companies\Support\Money;

/**
 * One direct-acquisition record as e-licitatie's `GetDirectAcquisitionList` answers it, reduced to what
 * the record keeps: the parties split into their fiscal code and name, the CPV split into code and label,
 * the values in bani. A row without its own id is not a record and is dropped.
 */
final readonly class DirectAcquisition
{
    public function __construct(
        public string $externalId,
        public ?string $publicCode,
        public string $objectName,
        public ?string $cpvCode,
        public ?string $cpvLabel,
        public ?string $supplierCui,
        public ?string $supplierName,
        public ?string $authorityCui,
        public ?string $authorityName,
        public ?string $stateLabel,
        public ?int $estimatedValueBani,
        public ?int $closingValueBani,
        public ?string $publishedAt,
        public ?string $finalizedAt,
    ) {
    }

    /**
     * @param  array<string, mixed>  $row
     */
    public static function fromArray(array $row): ?self
    {
        $id = $row['directAcquisitionId'] ?? null;

        if (! is_int($id) && ! (is_string($id) && $id !== '')) {
            return null;
        }

        $supplier = FiscalCode::splitLabelled(self::text($row['supplier'] ?? null));
        $authority = FiscalCode::splitLabelled(self::text($row['contractingAuthority'] ?? null));
        [$cpvCode, $cpvLabel] = self::splitCpv(self::text($row['cpvCode'] ?? null));

        $state = $row['sysDirectAcquisitionState'] ?? null;

        return new self(
            externalId: (string) $id,
            publicCode: self::nullable(self::text($row['uniqueIdentificationCode'] ?? null), 32),
            objectName: self::clip(self::text($row['directAcquisitionName'] ?? null), 500),
            cpvCode: $cpvCode,
            cpvLabel: $cpvLabel,
            supplierCui: $supplier['code'],
            supplierName: self::nullable($supplier['name'], 255),
            authorityCui: $authority['code'],
            authorityName: self::nullable($authority['name'], 255),
            stateLabel: self::nullable(self::text(is_array($state) ? ($state['text'] ?? null) : null), 80),
            estimatedValueBani: Money::baniFromLei(self::numeric($row['estimatedValueRon'] ?? null)),
            closingValueBani: Money::baniFromLei(self::numeric($row['closingValue'] ?? null)),
            publishedAt: self::nullable(self::text($row['publicationDate'] ?? null), 40),
            finalizedAt: self::nullable(self::text($row['finalizationDate'] ?? null), 40),
        );
    }

    /**
     * "<code> - <label>" as the API writes a CPV; the separator is space-hyphen-space, not the code's own
     * check-digit hyphen.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private static function splitCpv(string $value): array
    {
        if ($value === '') {
            return [null, null];
        }

        $parts = explode(' - ', $value, 2);

        return [self::nullable(trim($parts[0]), 16), self::nullable(trim($parts[1] ?? ''), 255)];
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    private static function numeric(mixed $value): int|float|null
    {
        return is_int($value) || is_float($value) ? $value : null;
    }

    private static function nullable(string $value, int $max): ?string
    {
        return $value === '' ? null : self::clip($value, $max);
    }

    private static function clip(string $value, int $max): string
    {
        return mb_substr($value, 0, $max);
    }
}
