<?php

declare(strict_types=1);

namespace Kern\Companies\Enums;

/**
 * Which source last wrote a row — the discriminator kept on every record so a fact can always be traced
 * to where it came from (ADR 0032). A code, not configuration: it names a source the package knows how to
 * read, not an address, which is in the environment.
 */
enum SourceName: string
{
    case Onrc = 'onrc';
    case MinisterulFinantelor = 'mf';
    case MfPayers = 'mf_payers';
    case Anaf = 'anaf';
    case SeapOpenData = 'seap_od';
    case Bpi = 'bpi';
    case Portal = 'portal';
    case Siruta = 'siruta';
    case GeoNames = 'geonames';
    case Caen = 'caen';
    case CaenAuthorized = 'caen_authorized';
    case Elicitatie = 'elicitatie';
}
