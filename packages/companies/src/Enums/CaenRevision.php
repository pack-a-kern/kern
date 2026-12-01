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
}
