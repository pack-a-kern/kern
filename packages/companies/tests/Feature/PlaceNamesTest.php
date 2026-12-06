<?php

declare(strict_types=1);

use Kern\Companies\Models\Company;
use Kern\Companies\Models\PlaceName;
use Kern\Companies\Models\TerritorialUnit;
use Kern\Companies\Reference\PlaceNames;

beforeEach(fn () => sirutaSlice());

/** @return array<string, array{0: int|null, 1: int|null}> each spelling held, "county / locality" => its codes */
function dictionary(): array
{
    return PlaceName::query()->orderBy('id')->get()->mapWithKeys(static fn (PlaceName $place): array => [
        "{$place->county_name} / {$place->locality_name}" => [$place->county_siruta_code, $place->locality_siruta_code],
    ])->all();
}

it('points each row at its spelling, held once with its codes, in the place its county was', function (): void {
    $rows = [
        ['cui' => '1', 'county_name' => 'Vâlcea', 'locality_name' => 'Comuna Dăeşti', 'line' => 1],
        ['cui' => '2', 'county_name' => 'Vâlcea', 'locality_name' => 'Comuna Dăeşti', 'line' => 2],
        ['cui' => '3', 'county_name' => 'Vâlcea', 'locality_name' => 'Runcu', 'line' => 3],
        ['cui' => '4', 'county_name' => null, 'locality_name' => null, 'line' => 4],   // no place: points at none
        ['cui' => '5', 'county_name' => 'VÂLCEA', 'locality_name' => 'Dăeşti', 'line' => 5],
    ];

    $placed = app(PlaceNames::class)->pointAtPlaces($rows);

    expect(array_keys($placed[0]))->toBe(['cui', 'place_name_id', 'line'])
        ->and($placed[0]['place_name_id'])->toBe($placed[1]['place_name_id'])
        ->and($placed[3]['place_name_id'])->toBeNull()
        ->and(dictionary())->toEqualCanonicalizing([
            'Vâlcea / Comuna Dăeşti' => [387, 169351],
            'Vâlcea / Runcu' => [387, null],   // two communes have a village Runcu: no guess
            'VÂLCEA / Dăeşti' => [387, 169351],
        ])
        // Held now: the same ids again, nothing added.
        ->and(app(PlaceNames::class)->pointAtPlaces($rows))->toBe($placed)
        ->and(PlaceName::query()->count())->toBe(3);
});

it('matches every spelling again when SIRUTA changes, dropping those nothing points at', function (): void {
    Company::create(['cui' => '1', 'name' => 'FIRMA 1', 'place_name_id' => placeId('Vâlcea', 'Runcu'), 'source' => 'onrc']);
    PlaceName::create(['county_name' => 'Vâlcea', 'locality_name' => 'Nicăieri', 'county_siruta_code' => 387]);

    // Mihăeşti's Runcu leaves the nomenclature: the name is now Dăeşti's alone.
    TerritorialUnit::query()->whereKey(172411)->delete();
    app(PlaceNames::class)->rematchAll();

    expect(dictionary())->toBe(['Vâlcea / Runcu' => [387, 169351]]);
});
