<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\GeoNames;

/**
 * What of a GeoNames country file a match needs, read once, line by line: the populated places by the SIRUTA
 * code of their commune or town and by name; each commune/town/municipality/sector unit (`ADM2`) by its SIRUTA
 * code; each county unit (`ADM1`) by GeoNames' own first-level code, and which first-level code each `ADM2`
 * sits in — the bridge to SIRUTA's counties.
 *
 * The file is GeoNames' `geoname` table, tab-separated, no header: 1 name, 2 ASCII name, 4 latitude,
 * 5 longitude, 6 feature class, 7 feature code, 10 first-level code, 11 second-level code, 14 population.
 */
final class GeoNamesPlaces
{
    /** Feature codes of an administrative seat, preferred over any other place of the same name. */
    private const SEAT_CODES = ['PPLC', 'PPLA', 'PPLA2', 'PPLA3', 'PPLA4'];

    /** @var array<string, array<string, array{0: string, 1: string, 2: int}>> unit code → name key → [lat, lng, rank] */
    private array $places = [];

    /** @var array<string, array{0: string, 1: string}> unit code → [lat, lng] */
    private array $units = [];

    /** @var array<string, array{0: string, 1: string}> first-level code → [lat, lng] */
    private array $counties = [];

    /** @var array<string, string> unit code → the first-level code it sits in */
    private array $countyOfUnit = [];

    private function __construct()
    {
    }

    /**
     * @param  resource  $stream  the country file's text
     */
    public static function fromCountryFile($stream): self
    {
        $read = new self();

        while (($line = fgets($stream)) !== false) {
            $row = explode("\t", rtrim($line, "\r\n"));

            if (count($row) < 15 || ! is_numeric($row[4]) || ! is_numeric($row[5])) {
                continue;
            }

            $point = [sprintf('%.6f', (float) $row[4]), sprintf('%.6f', (float) $row[5])];

            if ($row[6] === 'P') {
                $read->addPlace($row[11], ImportCoordinates::key($row[2]), $point, $row[7], (int) $row[14]);
            } elseif ($row[7] === 'ADM2') {
                $read->units[$row[11]] = $point;
                $read->countyOfUnit[$row[11]] = $row[10];
            } elseif ($row[7] === 'ADM1') {
                $read->counties[$row[10]] = $point;
            }
        }

        return $read;
    }

    /** @return array{0: string, 1: string}|null  the commune, town, municipality or sector with this SIRUTA code */
    public function unit(string $sirutaCode): ?array
    {
        return $this->units[$sirutaCode] ?? null;
    }

    /** @return array{0: string, 1: string}|null  the populated place of this name in the unit with this SIRUTA code */
    public function place(string $unitSirutaCode, string $nameKey): ?array
    {
        $found = $this->places[$unitSirutaCode][$nameKey] ?? null;

        return $found === null ? null : [$found[0], $found[1]];
    }

    /**
     * The county that holds these units (by their SIRUTA codes) — the first-level unit most of them sit in.
     *
     * @param  list<string>  $unitSirutaCodes
     * @return array{0: string, 1: string}|null
     */
    public function county(array $unitSirutaCodes): ?array
    {
        $votes = [];

        foreach ($unitSirutaCodes as $code) {
            if (isset($this->countyOfUnit[$code])) {
                $votes[$this->countyOfUnit[$code]] = ($votes[$this->countyOfUnit[$code]] ?? 0) + 1;
            }
        }

        if ($votes === []) {
            return null;
        }

        arsort($votes);

        return $this->counties[(string) array_key_first($votes)] ?? null;
    }

    /**
     * Keep, of the places sharing a name in one unit, the administrative seat first, then the most populous.
     *
     * @param  array{0: string, 1: string}  $point
     */
    private function addPlace(string $unit, string $key, array $point, string $featureCode, int $population): void
    {
        if ($unit === '' || $key === '') {
            return;
        }

        // A seat outranks any population; among equals, the larger place wins.
        $rank = (in_array($featureCode, self::SEAT_CODES, true) ? PHP_INT_MAX >> 1 : 0) + $population;
        $held = $this->places[$unit][$key] ?? null;

        if ($held === null || $rank > $held[2]) {
            $this->places[$unit][$key] = [$point[0], $point[1], $rank];
        }
    }
}
