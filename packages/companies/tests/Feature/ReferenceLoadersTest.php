<?php

declare(strict_types=1);

use Kern\Companies\Models\CaenCode;
use Kern\Companies\Models\CaenCorrespondence;
use Kern\Companies\Models\TerritorialUnit;
use Kern\Companies\Reference\LoadCaen;
use Kern\Companies\Reference\LoadCaenCorrespondence;
use Kern\Companies\Reference\LoadSiruta;

function csvFile(string $content): string
{
    $path = tempnam(sys_get_temp_dir(), 'companies-csv-');
    file_put_contents($path, $content);

    return $path;
}

it('loads SIRUTA with coordinates and reloads update in place', function (): void {
    $path = csvFile(
        "siruta_code,name,kind,parent_code,county_code,county_name,county_plate,region,latitude,longitude\n"
        . "1,CLUJ,county,,1,CLUJ,CJ,Nord-Vest,,\n"
        . "26563,CLUJ-NAPOCA,municipality,1,1,CLUJ,CJ,Nord-Vest,46.770439,23.591423\n",
    );

    expect(app(LoadSiruta::class)->load($path))->toBe(2)
        ->and(TerritorialUnit::query()->count())->toBe(2);

    $city = TerritorialUnit::query()->find(26563);
    expect($city->name)->toBe('CLUJ-NAPOCA')
        ->and($city->parent_code)->toBe(1)
        ->and((string) $city->latitude)->toBe('46.770439');

    app(LoadSiruta::class)->load(csvFile("siruta_code,name,kind\n26563,CLUJ NAPOCA,municipality\n"));

    expect(TerritorialUnit::query()->count())->toBe(2)
        ->and(TerritorialUnit::query()->find(26563)->name)->toBe('CLUJ NAPOCA');

    @unlink($path);
});

it('loads CAEN codes keyed by revision and code', function (): void {
    $path = csvFile(
        "revision,code,kind,parent_code,label\n"
        . "rev2,62,division,J,Computer programming\n"
        . "rev2,6201,class,62,Computer programming activities\n",
    );

    expect(app(LoadCaen::class)->load($path))->toBe(2)
        ->and(CaenCode::query()->where('revision', 'rev2')->count())->toBe(2);

    app(LoadCaen::class)->load(csvFile("revision,code,kind,label\nrev2,6201,class,Realizare software la comanda\n"));

    expect(CaenCode::query()->where(['revision' => 'rev2', 'code' => '6201'])->count())->toBe(1)
        ->and(CaenCode::query()->where(['revision' => 'rev2', 'code' => '6201'])->value('label'))->toBe('Realizare software la comanda');

    @unlink($path);
});

it('loads the CAEN revision correspondence', function (): void {
    $path = csvFile("from_revision,from_code,to_revision,to_code,note\nrev2,6201,rev3,6201,exact\n");

    expect(app(LoadCaenCorrespondence::class)->load($path))->toBe(1)
        ->and(CaenCorrespondence::query()->count())->toBe(1);

    @unlink($path);
});

it('rejects an unknown territorial kind', function (): void {
    expect(fn () => app(LoadSiruta::class)->load(csvFile("siruta_code,name,kind\n1,SOMEWHERE,planet\n")))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects a row whose column count does not match the header', function (): void {
    expect(fn () => app(LoadSiruta::class)->load(csvFile("siruta_code,name,kind\n1,ONLY-TWO\n")))
        ->toThrow(InvalidArgumentException::class);
});
