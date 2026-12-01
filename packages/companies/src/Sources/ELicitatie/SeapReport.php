<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\ELicitatie;

use DateTimeImmutable;
use Kern\Companies\Enums\ProcurementKind;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Support\FiscalCode;
use Kern\Companies\Support\Money;

/**
 * One row of an ADR "Achiziții publice" open-data report (the quarterly SEAP dumps on data.gov.ro), reduced
 * to the record's shape — the same columns the live API fills, so the two channels write the same table and
 * dedupe on `(kind, external_id)`. Two layouts: the direct-acquisition report and the contract (tender)
 * report, each mapped by the Ministry's own Romanian column headers (lower-cased by the reader).
 *
 * Direct-acquisition numbers are written `DA39615990` here but `39615990` by the API, so the leading letters
 * are stripped to the shared id. Dates are Excel serial numbers; they are converted to instants.
 *
 * @return array<string, mixed>|null a row for {@see CompanyProcurement}, or null if it has no usable id
 */
final readonly class SeapReport
{
    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    public static function directAcquisition(array $row, string $evidenceKey): ?array
    {
        $id = preg_replace('/^\D+/', '', self::text($row['numar achizitie directa'] ?? ''));

        if ($id === '' || $id === null) {
            return null;
        }

        return self::row(
            kind: ProcurementKind::DirectAcquisition,
            externalId: $id,
            publicCode: null,
            objectName: self::text($row['denumire achizitie'] ?? ''),
            cpvCode: self::text($row['cod cpv'] ?? ''),
            cpvLabel: self::text($row['denumire cpv'] ?? ''),
            supplierName: self::text($row['ofertant castigator'] ?? ''),
            supplierCui: self::text($row['cui ofertant castigator'] ?? ''),
            authorityName: self::text($row['autoritate contractanta'] ?? ''),
            authorityCui: self::text($row['cui autoritate contractanta'] ?? ''),
            stateLabel: self::text($row['tip contract'] ?? ''),
            valueLei: self::text($row['valoare achizitie (ron)'] ?? ''),
            publishedAt: self::text($row['data publicare'] ?? ''),
            finalizedAt: self::text($row['data finalizare'] ?? ''),
            evidenceKey: $evidenceKey,
        );
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    public static function contract(array $row, string $evidenceKey): ?array
    {
        // A contract is unique per award notice and lot; the notice id is SEAP-wide, the contract number is
        // only unique within an authority, so the notice (plus lot) is the identity.
        $notice = self::text($row['numar anunt atribuire'] ?? '');
        $lot = self::text($row['numar lot'] ?? '');

        if ($notice === '') {
            return null;
        }

        $externalId = $lot === '' ? $notice : "{$notice}/{$lot}";

        return self::row(
            kind: ProcurementKind::Tender,
            externalId: mb_substr($externalId, 0, 32),
            publicCode: self::text($row['numar contract'] ?? ''),
            objectName: self::text($row['tip procedura'] ?? ''),
            cpvCode: self::text($row['cod cpv'] ?? ''),
            cpvLabel: self::text($row['denumire cpv'] ?? ''),
            supplierName: self::text($row['ofertant castigator'] ?? ''),
            supplierCui: self::text($row['cui ofertant castigator'] ?? ''),
            authorityName: self::text($row['autoritate contractanta'] ?? ''),
            authorityCui: self::text($row['cui autoritate contractanta'] ?? ''),
            stateLabel: self::text($row['tip contract'] ?? ''),
            valueLei: self::text($row['valoare contract (ron)'] ?? ''),
            publishedAt: null,
            finalizedAt: self::text($row['data contract'] ?? ''),
            evidenceKey: $evidenceKey,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(
        ProcurementKind $kind,
        string $externalId,
        ?string $publicCode,
        string $objectName,
        string $cpvCode,
        string $cpvLabel,
        string $supplierName,
        string $supplierCui,
        string $authorityName,
        string $authorityCui,
        string $stateLabel,
        string $valueLei,
        ?string $publishedAt,
        ?string $finalizedAt,
        string $evidenceKey,
    ): array {
        return [
            'kind' => $kind->value,
            'external_id' => $externalId,
            'public_code' => self::clip($publicCode ?? '', 32),
            'object_name' => mb_substr($objectName === '' ? '—' : $objectName, 0, 500),
            'cpv_code' => self::clip($cpvCode, 16),
            'cpv_label' => self::clip($cpvLabel, 255),
            'supplier_cui' => FiscalCode::normalize($supplierCui),
            'supplier_name' => self::clip($supplierName, 255),
            'authority_cui' => FiscalCode::normalize($authorityCui),
            'authority_name' => self::clip($authorityName, 255),
            'state_label' => self::clip($stateLabel, 80),
            'estimated_value_bani' => Money::baniFromLei(self::numeric($valueLei)),
            'closing_value_bani' => Money::baniFromLei(self::numeric($valueLei)),
            'published_at' => self::instant($publishedAt),
            'finalized_at' => self::instant($finalizedAt),
            'source' => SourceName::SeapOpenData->value,
            'raw_object_key' => $evidenceKey,
        ];
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private static function clip(string $value, int $max): ?string
    {
        $value = trim($value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }

    private static function numeric(string $value): ?float
    {
        $value = str_replace([' ', ','], ['', '.'], trim($value));

        return is_numeric($value) ? (float) $value : null;
    }

    /**
     * ADR writes dates as Excel serial numbers (days since 1899-12-30, the fraction being the time of day).
     * A plain `Y-m-d` string (should the reader hand one back) is passed through.
     */
    private static function instant(?string $value): ?string
    {
        $value = $value === null ? '' : trim($value);

        if ($value === '') {
            return null;
        }

        if (is_numeric($value)) {
            $serial = (float) $value;

            if ($serial <= 0) {
                return null;
            }

            $days = (int) floor($serial);
            $seconds = (int) round(($serial - $days) * 86400);

            return (new DateTimeImmutable('1899-12-30'))
                ->modify("+{$days} days +{$seconds} seconds")
                ->format('Y-m-d H:i:s');
        }

        $time = strtotime($value);

        return $time === false ? null : date('Y-m-d H:i:s', $time);
    }
}
