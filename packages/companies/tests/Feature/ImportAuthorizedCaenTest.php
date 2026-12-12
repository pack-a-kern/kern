<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Http\FetchResponse;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyCaen;
use Kern\Companies\Queries\CompanyProfile;
use Kern\Companies\Queries\CompanySearch;
use Kern\Companies\Sources\Onrc\ImportAuthorizedCaen;

beforeEach(fn () => referencesLoaded());

function authorizedCaenCsv(): string
{
    // The real OD_CAEN_AUTORIZAT shape: caret-delimited, BOM, CRLF.
    $header = "\u{FEFF}COD_INMATRICULARE^COD_CAEN_AUTORIZAT^VER_CAEN_AUTORIZAT";
    $rows = [
        'J40/1234/2020^4110^2',   // principal and authorised (Rev.2 = edition 2)
        'J40/1234/2020^6820^2',   // authorised only, Rev.2
        'J40/1234/2020^4120^3',   // authorised only, Rev.3 (edition 3)
        'J40/1234/2020^^2',       // no code — skipped
        'J12/99/2001^4711^1',      // a company not in ext_companies — kept by reg_com regardless
    ];

    return $header . "\r\n" . implode("\r\n", $rows) . "\r\n";
}

function authorizedCaenFetcher(): HttpFetcher
{
    return new class () implements HttpFetcher {
        public function get(string $url, array $headers = []): FetchResponse
        {
            return new FetchResponse(200, json_encode(['result' => ['results' => [[
                'id' => 'ds-onrc', 'title' => 'Firme ... 04.11.2026', 'metadata_modified' => '2026-11-06T00:00:00', 'organization' => ['name' => 'onrc'],
                'resources' => [
                    ['id' => 'ca', 'format' => 'CSV', 'url' => 'https://data.gov.ro/d/x/resource/ca/download/od_caen_autorizat.csv', 'last_modified' => '2026-11-06T00:00:00', 'size' => 400],
                ],
            ]]]], JSON_THROW_ON_ERROR));
        }

        public function post(string $url, string $body, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function download(string $url, string $destPath, array $headers = []): FetchResponse
        {
            file_put_contents($destPath, authorizedCaenCsv());

            return new FetchResponse(200, '');
        }
    };
}

it('loads every authorised activity, and finds companies by one that is not their principal CAEN', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, authorizedCaenFetcher());

    // EXEMPLU: principal CAEN 4110, also authorised for 6820.
    Company::query()->create([
        'cui' => '12345674', 'name' => 'EXEMPLU IMPEX S.R.L.', 'reg_com' => 'J40/1234/2020',
        'caen_code' => '4110', 'caen_revision' => 'rev2', 'source' => 'onrc',
    ]);

    $run = app(ImportAuthorizedCaen::class)->import();

    expect($run->rows_written)->toBe(4)                       // the empty-code row is skipped
        ->and(CompanyCaen::query()->count())->toBe(4);

    // The caret delimiter and edition code landed verbatim.
    $one = CompanyCaen::query()->where('reg_com', 'J40/1234/2020')->where('caen_code', '6820')->sole();
    expect($one->caen_version)->toBe('2');

    $search = app(CompanySearch::class);

    // 6820 is NOT EXEMPLU's principal CAEN, but it is authorised — so it is found.
    expect($search->byCaen('6820')->pluck('cui')->all())->toBe(['12345674'])
        ->and($search->byCaen('6820', includeAuthorized: false))->toHaveCount(0)
        ->and($search->byCaen('4110')->pluck('cui')->all())->toBe(['12345674']);

    // The edition code maps to the revision: 6820 is authorised under Rev.2, 4120 under Rev.3.
    expect($search->byCaen('6820', 'rev2')->pluck('cui')->all())->toBe(['12345674'])
        ->and($search->byCaen('6820', 'rev3'))->toHaveCount(0)
        ->and($search->byCaen('4120', 'rev3')->pluck('cui')->all())->toBe(['12345674'])
        ->and($search->byCaen('4120', 'rev2'))->toHaveCount(0);

    // The profile lists all authorised activities, each with the CAEN edition it is in.
    $profile = app(CompanyProfile::class)->forCui('12345674');
    expect(array_map(static fn (array $a): string => $a['code'] . '/' . $a['revision']?->value, $profile->authorizedCaen))
        ->toBe(['4110/rev2', '4120/rev3', '6820/rev2']);
});

it('is a command of its own, and still a step the ONRC import can be told to run', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, authorizedCaenFetcher());

    $this->artisan('companies:import-onrc-activities')
        ->expectsOutputToContain('ONRC authorised activities: success — 4 rows')
        ->assertSuccessful();

    expect(CompanyCaen::query()->count())->toBe(4);

    $this->artisan('companies:import-onrc', ['--only' => 'caen'])
        ->expectsOutputToContain('ONRC authorised activities: skipped_unchanged')
        ->assertSuccessful();

    $this->artisan('companies:import-onrc', ['--only' => 'activities'])
        ->expectsOutputToContain('--only must be "status", "firme" or "caen".')
        ->assertFailed();
});
