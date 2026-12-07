<?php

declare(strict_types=1);

namespace Kern\Companies\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Kern\Companies\Models\TerritorialUnit;
use Kern\Companies\Reference\SirutaPlaces;

/**
 * A place written as names — a county and a locality, in any spelling, with or without diacritics, prefix or
 * dashes ("vaslui" / "municipiul-vaslui") — answered with its SIRUTA codes and official names, so a page
 * addressed by names can ask for the procurement there by code. 404 when the county or locality does not resolve.
 */
final class PlaceController
{
    /** A county (`county`) and, optionally, a locality in it (`locality`), by name, answered with their SIRUTA codes. */
    public function resolve(Request $request): JsonResponse
    {
        $input = $request->validate([
            'county' => ['required', 'string', 'max:64'],
            'locality' => ['nullable', 'string', 'max:120'],
        ]);
        $locality = isset($input['locality']) && is_string($input['locality']) ? $input['locality'] : null;
        [$county, $unit] = (new SirutaPlaces())->locate((string) $input['county'], $locality);

        if ($county === null || ($locality !== null && $unit === null)) {
            return new JsonResponse(['message' => 'No such place.'], 404);
        }

        $names = TerritorialUnit::query()->whereIn('siruta_code', array_filter([$county, $unit]))->pluck('name', 'siruta_code');

        return new JsonResponse([
            'county' => ['siruta_code' => $county, 'name' => $names[$county] ?? null],
            'locality' => $unit === null ? null : ['siruta_code' => $unit, 'name' => $names[$unit] ?? null],
        ]);
    }
}
