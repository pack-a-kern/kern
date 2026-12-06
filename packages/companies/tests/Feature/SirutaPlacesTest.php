<?php

declare(strict_types=1);

use Kern\Companies\Reference\SirutaPlaces;

beforeEach(fn () => sirutaSlice());

it('places a locality in its county and administrative unit, however the register spells them', function (?string $county, ?string $locality, array $codes): void {
    expect((new SirutaPlaces())->locate($county, $locality))->toBe($codes);
})->with([
    'a commune, cedilla and capitals' => ['VÂLCEA', 'Dăeşti', [387, 169351]],
    'the county with its prefix, comma-below diacritics' => ['Județul Vâlcea', 'DĂEȘTI', [387, 169351]],
    'a municipality written without its prefix' => ['BRAŞOV', 'Braşov', [83, 40198]],
    'a village two communes do not share names its commune' => ['Vâlcea', 'Buşeşti', [387, 172377]],
    'a village two communes share answers no unit' => ['Vâlcea', 'Runcu', [387, null]],
    'a village with its commune after a comma, as ONRC writes it' => ['Vâlcea', 'Sat Runcu, Comuna Mihăeşti', [387, 172377]],
    'a locality with its municipality after a comma' => ['Braşov', 'Loc. Braşov, Municipiul Braşov', [83, 40198]],
    'the old spelling, î inside a word for â' => ['Vîlcea', 'Sat Dăeşti, Comuna Mihîeşti', [387, 172377]],
    'an unknown unit after the comma falls back to the village' => ['Vâlcea', 'Sat Buşeşti, Comuna Nicăieri', [387, 172377]],
    'a Bucharest sector, unaccented' => ['MUNICIPIUL BUCUREŞTI', 'BUCURESTI Sectorul 2', [403, 179150]],
    'a Bucharest sector, as ONRC writes it' => ['Bucureşti', 'Bucureşti Sectorul 1', [403, 179141]],
    'Bucharest with no sector is the municipality' => ['Bucureşti', 'Bucureşti', [403, 179132]],
    'the old spelling without diacritics, i for â' => ['VILCEA', 'RIMNICU VILCEA', [387, 167473]],
    'a name SIRUTA writes without its î' => ['Vâlcea', 'Sat Râşca, Comuna Râsca', [387, 59238]],
    'an abbreviated town' => ['Vâlcea', 'RM. VALCEA', [387, 167473]],
    'a town with two words abbreviated' => ['Vâlcea', 'DR.TR.SEVERIN', [387, 99999]],
    'a village and its unit split by a spaced dash, the unit abbreviated' => ['Vâlcea', 'Sat Runcu - Com. Mihăeşti', [387, 172377]],
    'a Bucharest sector numbered twice' => ['MUNICIPIUL BUCUREŞTI', '1 Sectorul 1', [403, 179141]],
    'a Bucharest sector with its municipality after a dash' => ['MUNICIPIUL BUCUREŞTI', 'Sector 2 - Mun. Bucureşti Sectorul 2', [403, 179150]],
    'a foreign city filed under a sector answers no unit' => ['MUNICIPIUL BUCUREŞTI', 'PARIS Sectorul 1', [403, null]],
    'an unknown locality keeps its county' => ['Vâlcea', 'Nicăieri', [387, null]],
    'an unknown county answers nothing' => ['Atlantida', 'Dăeşti', [null, null]],
    'no names at all' => [null, null, [null, null]],
]);
