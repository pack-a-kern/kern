<?php

declare(strict_types=1);

namespace Kern\Companies\Enums;

/**
 * The kind of a SIRUTA territorial unit, from the official nomenclature's level codes reduced to the set a
 * company's address needs. A county holds municipalities, towns and communes; a commune holds villages; a
 * city may be split into sectors (Bucharest). A company is placed at a locality, whose county is its
 * parent.
 */
enum TerritorialKind: string
{
    case County = 'county';
    case Municipality = 'municipality';
    case Town = 'town';
    case Commune = 'commune';
    case Village = 'village';
    case Sector = 'sector';
}
