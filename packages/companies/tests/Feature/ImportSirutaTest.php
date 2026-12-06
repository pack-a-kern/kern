<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Enums\RunStatus;
use Kern\Companies\Enums\TerritorialKind;
use Kern\Companies\Http\FetchResponse;
use Kern\Companies\Models\PlaceName;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Models\TerritorialUnit;
use Kern\Companies\Sources\Siruta\ImportSiruta;

/** Rows of the real SIRUTA file (siruta_s1_2026.csv), one of each kind of place, as INS publishes them. */
function sirutaCsv(): string
{
    return "\u{FEFF}SIRUTA;DENLOC;CODP;JUD;SIRSUP;TIP;NIV;MED;REGIUNE;FSJ;NUTS;LAU\n"
        . "10;JUDEŢUL ALBA;0;1;1;40;1;0;7;1;RO121;\n"
        . "1017;MUNICIPIUL ALBA IULIA;0;1;10;1;2;1;7;1;RO121;RO_1017\n"
        . "1026;ALBA IULIA;510005;1;1017;9;3;1;7;1;RO121;\n"
        . "1035;BĂRĂBANŢ;510001;1;1017;10;3;1;7;1;RO121;\n"
        . "1213;MUNICIPIUL AIUD;0;1;10;4;2;1;7;1;RO121;RO_1213\n"
        . "1277;CIUMBRUD;515202;1;1213;11;3;1;7;1;RO121;\n"
        . "1151;ORAŞ ABRUD;0;1;10;2;2;1;7;1;RO121;RO_1151\n"
        . "1160;ABRUD;515100;1;1151;17;3;1;7;1;RO121;\n"
        . "2130;ALBAC;0;1;10;3;2;3;7;1;RO121;RO_2130\n"
        . "2149;ALBAC;517005;1;2130;22;3;3;7;1;RO121;\n"
        . "2210;DUPĂ PLEŞE;517013;1;2130;23;3;3;7;1;RO121;\n"
        . "403;MUNICIPIUL BUCUREŞTI;0;40;1;40;1;0;8;42;RO321;\n"
        . "179132;MUNICIPIUL BUCUREŞTI;0;40;403;9;2;1;8;42;RO321;RO_179132\n"
        . "179141;BUCUREŞTI SECTORUL 1;10013;40;179132;6;3;1;8;42;RO321;\n";
}

/**
 * Lines of the real GeoNames RO.txt for those places (the alternate-names column cut short): the county units
 * (ADM1), the communes/towns/municipalities under their SIRUTA codes (ADM2), and the populated places (P),
 * each filed under the SIRUTA code of its commune or town.
 */
function geoNamesZip(): string
{
    $lines = [
        "686581\tAlba\tAlba\tAlba County\t46.06817\t23.57245\tA\tADM1\tRO\t\t01\t\t\t\t325941\t\t249\tEurope/Bucharest\t2026-04-16",
        "683504\tBucurești\tBucuresti\tBucharest\t44.43981\t26.07565\tA\tADM1\tRO\t\t10\t\t\t\t1713832\t\t72\tEurope/Bucharest\t2026-10-18",
        "8299636\tMunicipiul Alba Iulia\tMunicipiul Alba Iulia\t1017\t46.06346\t23.57494\tA\tADM2\tRO\t\t01\t1017\t\t\t64227\t\t221\tEurope/Bucharest\t2025-03-24",
        "8299637\tMunicipiul Aiud\tMunicipiul Aiud\t1213\t46.3044\t23.69751\tA\tADM2\tRO\t\t01\t1213\t\t\t21307\t\t288\tEurope/Bucharest\t2025-03-24",
        "686711\tOraş abrud\tOras abrud\t1151\t46.27409\t23.06129\tA\tADM2\tRO\t\t01\t1151\t\t\t0\t\t594\tEurope/Bucharest\t2016-08-26",
        "686579\tComuna Albac\tComuna Albac\t2130\t46.45246\t22.95027\tA\tADM2\tRO\t\t01\t2130\t\t\t1846\t\t627\tEurope/Bucharest\t2025-02-26",
        "8335003\tMunicipiul Bucureşti\tMunicipiul Bucuresti\t179132\t44.432\t26.106\tA\tADM2\tRO\t\t10\t179132\t\t\t0\t\t82\tEurope/Bucharest\t2012-06-10",
        "686578\tAlba Iulia\tAlba Iulia\tAlba Julia\t46.06667\t23.58333\tP\tPPLA\tRO\t\t01\t1017\t\t\t64227\t\t219\tEurope/Bucharest\t2025-06-11",
        "685437\tBărăbanț\tBarabant\t\t46.0993\t23.58487\tP\tPPL\tRO\t\t01\t1017\t\t\t2145\t\t227\tEurope/Bucharest\t2013-04-21",
        "681432\tCiumbrud\tCiumbrud\t\t46.3081\t23.76222\tP\tPPL\tRO\t\t01\t1213\t\t\t1504\t\t254\tEurope/Bucharest\t2013-04-21",
        "686712\tAbrud\tAbrud\tAbrudbanya\t46.27406\t23.06339\tP\tPPLA2\tRO\t\t01\t1151\t\t\t6122\t\t598\tEurope/Bucharest\t2016-02-07",
        // A second "Abrud", in another county's commune: never a candidate for Alba's town.
        "686713\tAbrud\tAbrud\t\t44.14594\t27.97832\tP\tPPL\tRO\t\t14\t60883\t\t\t0\t\t40\tEurope/Bucharest\t2012-01-18",
        "686580\tAlbac\tAlbac\tAlbak\t46.45246\t22.95164\tP\tPPLA2\tRO\t\t01\t2130\t\t\t2168\t\t626\tEurope/Bucharest\t2026-08-30",
        "11048317\tSector 1\tSector 1\tSectorul 1\t44.49239\t26.04831\tP\tPPLX\tRO\t\t10\t179132\t11055041\t\t225453\t\t86\tEurope/Bucharest\t2026-09-14",
    ];

    $path = tempnam(sys_get_temp_dir(), 'geonames-test-');
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('RO.txt', implode("\n", $lines) . "\n");
    $zip->close();

    $bytes = (string) file_get_contents($path);
    unlink($path);

    return $bytes;
}

function sirutaFetcher(): HttpFetcher
{
    return new class () implements HttpFetcher {
        public function get(string $url, array $headers = []): FetchResponse
        {
            return new FetchResponse(200, json_encode(['result' => ['results' => [[
                'id' => 'ds-siruta', 'title' => 'SIRUTA 2026', 'metadata_modified' => '2026-08-11T00:00:00', 'organization' => ['name' => 'institutul-national-de-statistica'],
                'resources' => [
                    ['id' => 'rs', 'format' => 'CSV', 'url' => 'https://data.gov.ro/d/x/resource/rs/download/siruta.csv', 'last_modified' => '2026-08-11T00:00:00', 'size' => 10],
                ],
            ]]]], JSON_THROW_ON_ERROR));
        }

        public function post(string $url, string $body, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function download(string $url, string $destPath, array $headers = []): FetchResponse
        {
            file_put_contents($destPath, str_ends_with($url, 'RO.zip') ? geoNamesZip() : sirutaCsv());

            return new FetchResponse(200, '');
        }
    };
}

/** @return array{0: ?string, 1: ?string} */
function coordinates(int $code): array
{
    $unit = TerritorialUnit::query()->findOrFail($code);

    return [$unit->latitude, $unit->longitude];
}

it('reads every kind of place by INS\'s TIP codes, naming each place\'s county', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, sirutaFetcher());
    // A spelling held before SIRUTA was: the import matches it.
    $held = PlaceName::create(['county_name' => 'Alba', 'locality_name' => 'Ciumbrud']);
    Kern\Companies\Models\Company::create(['cui' => '1', 'name' => 'FIRMA', 'place_name_id' => $held->id, 'source' => 'onrc']);

    ['siruta' => $run] = app(ImportSiruta::class)->import();
    $place = $held->refresh();

    $kinds = TerritorialUnit::query()->pluck('kind', 'siruta_code')->map(static fn (TerritorialKind $kind): string => $kind->value)->all();

    expect($run->rows_written)->toBe(14)
        ->and($kinds)->toEqual([
            10 => 'county', 1017 => 'municipality', 1026 => 'locality', 1035 => 'locality',
            1213 => 'municipality', 1277 => 'village', 1151 => 'town', 1160 => 'locality',
            2130 => 'commune', 2149 => 'village', 2210 => 'village',
            403 => 'county', 179132 => 'locality', 179141 => 'sector',
        ])
        ->and(TerritorialUnit::query()->find(1277)->county_name)->toBe('JUDEŢUL ALBA')
        ->and(TerritorialUnit::query()->find(1277)->parent_code)->toBe(1213)
        ->and([$place->county_siruta_code, $place->locality_siruta_code])->toBe([10, 1213]);   // the village names its municipality
});

it('places SIRUTA with GeoNames in the same run, matching within each commune and town', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, sirutaFetcher());

    ['coordinates' => $run] = app(ImportSiruta::class)->import();

    expect($run->status)->toBe(RunStatus::Success)
        ->and($run->message)->toBe('13 of 14 places located; 1 have no match.')
        ->and(coordinates(10))->toBe(['46.068170', '23.572450'])         // county, through its units' first-level code
        ->and(coordinates(1213))->toBe(['46.304400', '23.697510'])       // municipality, its own unit
        ->and(coordinates(1277))->toBe(['46.308100', '23.762220'])       // village, by name within Aiud
        ->and(coordinates(1035))->toBe(['46.099300', '23.584870'])       // Bărăbanţ ≡ Bărăbanț, accents aside
        ->and(coordinates(1160))->toBe(['46.274060', '23.063390'])       // Abrud: Alba's, not the other one
        ->and(coordinates(179132))->toBe(['44.432000', '26.106000'])     // Bucharest: a unit under its own code
        ->and(coordinates(179141))->toBe(['44.492390', '26.048310'])     // Sector 1, by its number
        ->and(coordinates(2210))->toBe([null, null])                    // no match: no guess
        ->and(Storage::disk('companies-test')->allFiles('companies/geonames'))->toHaveCount(1);
});

it('does not read GeoNames again while the places loaded are already located', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, sirutaFetcher());

    app(ImportSiruta::class)->import();
    ['siruta' => $siruta, 'coordinates' => $coordinates] = app(ImportSiruta::class)->import();

    expect($siruta->status)->toBe(RunStatus::SkippedUnchanged)
        ->and($coordinates)->toBeNull()
        ->and(SourceRun::query()->where('source', 'geonames')->count())->toBe(1);
});

it('fails on a TIP code it does not know, rather than filing the place under a guess', function (): void {
    Storage::fake('companies-test');
    $fetcher = new class () implements HttpFetcher {
        public function get(string $url, array $headers = []): FetchResponse
        {
            return sirutaFetcher()->get($url, $headers);
        }

        public function post(string $url, string $body, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function download(string $url, string $destPath, array $headers = []): FetchResponse
        {
            file_put_contents($destPath, "SIRUTA;DENLOC;CODP;JUD;SIRSUP;TIP;NIV;MED;REGIUNE;FSJ;NUTS;LAU\n99;LOC NOU;0;1;10;77;3;1;7;1;RO121;\n");

            return new FetchResponse(200, '');
        }
    };
    app()->instance(HttpFetcher::class, $fetcher);

    expect(fn () => app(ImportSiruta::class)->import())->toThrow(RuntimeException::class, 'SIRUTA TIP 77');
});

it('refuses a GeoNames file that locates too few places, keeping the coordinates held', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, sirutaFetcher());
    app(ImportSiruta::class)->import();
    $before = TerritorialUnit::query()->whereNotNull('latitude')->count();

    // A truncated download: one county line, nothing else.
    $truncated = new class () implements HttpFetcher {
        public function get(string $url, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function post(string $url, string $body, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function download(string $url, string $destPath, array $headers = []): FetchResponse
        {
            $zip = new ZipArchive();
            $zip->open($destPath, ZipArchive::OVERWRITE);
            $zip->addFromString('RO.txt', "686581\tAlba\tAlba\t\t46.06817\t23.57245\tA\tADM1\tRO\t\t01\t\t\t\t325941\t\t249\tEurope/Bucharest\t2026-04-16\n");
            $zip->close();

            return new FetchResponse(200, '');
        }
    };
    app()->instance(HttpFetcher::class, $truncated);
    app()->forgetInstance(Kern\Companies\Sources\DataGov\BulkFetch::class);

    expect(fn () => app(Kern\Companies\Sources\GeoNames\ImportCoordinates::class)->import())
        ->toThrow(Kern\Companies\Ingestion\SnapshotRefused::class, 'under the 90% expected');

    expect(TerritorialUnit::query()->whereNotNull('latitude')->count())->toBe($before)
        ->and($before)->toBe(13);
});
