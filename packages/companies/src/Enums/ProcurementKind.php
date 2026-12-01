<?php

declare(strict_types=1);

namespace Kern\Companies\Enums;

/**
 * The two shapes of public procurement SEAP/e-licitatie answers for (ADR 0032): a direct acquisition (a
 * low-value purchase, `achiziție directă`) and a tender (a contract notice, `licitație`). Both land in the
 * one procurement table, told apart by this.
 */
enum ProcurementKind: string
{
    case DirectAcquisition = 'direct_acquisition';
    case Tender = 'tender';
}
