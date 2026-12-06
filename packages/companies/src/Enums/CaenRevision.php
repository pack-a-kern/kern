<?php

declare(strict_types=1);

namespace Kern\Companies\Enums;

/**
 * Which revision of the activity nomenclature a CAEN code speaks (ADR 0032). Rev.2 and Rev.3 are both in
 * the wild: Rev.3 (Ordin INS 377/2024) replaced Rev.2 on 1 January 2025, but a company carries its old
 * code until it migrates, so a figure read today may be in either. A code is never stored without saying
 * which this is.
 */
enum CaenRevision: string
{
    case Rev2 = 'rev2';
    case Rev3 = 'rev3';

    /**
     * The edition code this revision is in ONRC's nomenclature (`N_VERSIUNE_CAEN.COD`, which ONRC's
     * `OD_CAEN_AUTORIZAT` file writes as `VER_CAEN_AUTORIZAT`): "2" = Versiunea 2008 (Rev.2), "3" = Versiunea
     * 2025 (Rev.3). The older editions "0" (1998) and "1" (2003) are pre-Rev.2 and outside the record.
     */
    public function datagovVersion(): string
    {
        return match ($this) {
            self::Rev2 => '2',
            self::Rev3 => '3',
        };
    }

    /** The revision an ONRC edition code is, or null for an edition outside the record (1998, 2003). */
    public static function fromDatagovVersion(string $version): ?self
    {
        foreach (self::cases() as $revision) {
            if ($revision->datagovVersion() === trim($version)) {
                return $revision;
            }
        }

        return null;
    }
}
