<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Kern\Companies\Enums\CaenRevision;
use Kern\Companies\Models\CaenCode;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyCaen;
use Kern\Companies\Reference\PrincipalCaen;

/** A company with its ONRC list: code => the editions ("2", "3", or the 2003 "1") it holds it in. */
function listedCompany(string $cui, array $list): void
{
    Company::query()->create(['cui' => $cui, 'name' => "FIRMA {$cui}", 'reg_com' => "J40/{$cui}/2020", 'source' => 'onrc']);

    foreach ($list as $code => $editions) {
        foreach ($editions as $edition) {
            CompanyCaen::query()->create(['reg_com' => "J40/{$cui}/2020", 'caen_code' => (string) $code, 'caen_version' => $edition, 'source' => 'caen_authorized']);
        }
    }
}

beforeEach(function (): void {
    // 6110 and 0150 in both editions; 1413 only Rev.2; 4100 only Rev.3.
    foreach ([['rev2', '6110'], ['rev3', '6110'], ['rev2', '0150'], ['rev3', '0150'], ['rev2', '1413'], ['rev3', '4100']] as [$revision, $code]) {
        CaenCode::query()->create(['revision' => $revision, 'code' => $code, 'kind' => 'class', 'label' => "{$code} {$revision}"]);
    }
});

it('takes the edition the company\'s ONRC list holds the code in, Rev.3 where it holds both', function (): void {
    listedCompany('1', ['6110' => ['2', '3']]);
    listedCompany('2', ['6110' => ['2']]);
    listedCompany('3', ['6110' => ['3']]);

    expect(app(PrincipalCaen::class)->resolve(['1' => '6110', '2' => '6110', '3' => '6110']))->toBe([
        '1' => ['code' => '6110', 'revision' => CaenRevision::Rev3],
        '2' => ['code' => '6110', 'revision' => CaenRevision::Rev2],
        '3' => ['code' => '6110', 'revision' => CaenRevision::Rev3],
    ]);
});

it('reads a code the list does not hold by the nomenclature: Rev.2 only if only Rev.2 has it, else Rev.3', function (): void {
    // ANAF has moved these companies on; their ONRC lists still speak Rev.2, or the 2003 edition.
    listedCompany('1', ['4120' => ['2']]);
    listedCompany('2', ['6024' => ['1']]);
    listedCompany('3', []);

    expect(app(PrincipalCaen::class)->resolve(['1' => '4100', '2' => '6110', '3' => '1413']))->toBe([
        '1' => ['code' => '4100', 'revision' => CaenRevision::Rev3],
        '2' => ['code' => '6110', 'revision' => CaenRevision::Rev3],
        '3' => ['code' => '1413', 'revision' => CaenRevision::Rev2],
    ]);
});

it('gives a code no edition has no edition, and puts back the leading zero ANAF drops', function (): void {
    expect(app(PrincipalCaen::class)->resolve(['1' => '9999', '2' => '150']))->toBe([
        '1' => ['code' => '9999', 'revision' => null],
        '2' => ['code' => '0150', 'revision' => CaenRevision::Rev3],
    ]);
});

it('reads a whole batch in two queries', function (): void {
    $codes = [];

    foreach (range(1, 20) as $i) {
        listedCompany((string) $i, ['6110' => ['2']]);
        $codes[(string) $i] = '6110';
    }

    DB::enableQueryLog();
    app(PrincipalCaen::class)->resolve($codes);

    expect(DB::getQueryLog())->toHaveCount(2);
});
