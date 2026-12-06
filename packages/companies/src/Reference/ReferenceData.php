<?php

declare(strict_types=1);

namespace Kern\Companies\Reference;

use Kern\Companies\Enums\RunStatus;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Ingestion\IngestionLedger;
use Kern\Companies\Models\SourceRun;

/**
 * The data every other import builds on, loaded together by `companies:import-references`
 * ({@see ImportReferences}): SIRUTA with its GeoNames coordinates (what a place resolves to), the CAEN
 * nomenclature (what edition and label an activity code has) and the Ministry of Finance taxpayer register (where
 * a public authority is). An import that builds on it — ONRC, the accounts, SEAP, ANAF's background refresh —
 * refuses to start until each has loaded once, so a fresh record is never filled with places, activities and
 * authorities that resolve to nothing.
 */
final readonly class ReferenceData
{
    /** The sources it is made of, in the order they load; the status screen shows them as one. */
    public const SOURCES = [SourceName::Siruta, SourceName::GeoNames, SourceName::Caen, SourceName::MfPayers];

    /** What must have loaded once. GeoNames only adds coordinates, so a place resolves without it. */
    private const REQUIRED = [SourceName::Siruta, SourceName::Caen, SourceName::MfPayers];

    public function __construct(private IngestionLedger $ledger)
    {
    }

    /** Stop `$source` — recorded as a failed run, so the screen shows why — unless the reference data has loaded once. */
    public function require(SourceName $source): void
    {
        $loaded = SourceRun::query()
            ->whereIn('source', array_map(static fn (SourceName $required): string => $required->value, self::REQUIRED))
            ->where('status', RunStatus::Success)
            ->distinct()
            ->pluck('source')
            ->all();

        $missing = array_filter(self::REQUIRED, static fn (SourceName $required): bool => ! in_array($required->value, $loaded, true));

        if ($missing !== []) {
            $this->ledger->refuse($source, sprintf(
                'The reference data is not loaded yet (%s): run companies:import-references first.',
                implode(', ', array_map(static fn (SourceName $required): string => $required->value, $missing)),
            ));
        }
    }
}
