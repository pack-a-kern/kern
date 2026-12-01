<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Enums\CaenRevision;
use Kern\Companies\Enums\RunStatus;
use Kern\Companies\Http\FetchResponse;
use Kern\Companies\Models\CaenCode;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Sources\Onrc\ImportCaenCodes;

/** A fetcher that answers the CKAN search with a catalogue and each download with its file's bytes. */
function fakeOnrcCaen(): HttpFetcher
{
    return new class () implements HttpFetcher {
        public function get(string $url, array $headers = []): FetchResponse
        {
            // N_CAEN and N_VERSIUNE_CAEN live together in the companion "Nomenclatoare…" dataset.
            return new FetchResponse(200, json_encode(['result' => ['results' => [[
                'id' => 'ds-nom', 'title' => 'Nomenclatoare utilizate în decodificarea stării firmei', 'metadata_modified' => '2026-05-06T00:00:00',
                'resources' => [
                    ['id' => 'rc', 'format' => 'CSV', 'url' => 'https://data.gov.ro/d/ds-nom/resource/rc/download/N_CAEN.csv', 'last_modified' => '2026-05-06T00:00:00', 'size' => 400],
                    ['id' => 'rv', 'format' => 'CSV', 'url' => 'https://data.gov.ro/d/ds-nom/resource/rv/download/N_VERSIUNE_CAEN.csv', 'last_modified' => '2026-05-06T00:00:00', 'size' => 200],
                ],
            ]]]], JSON_THROW_ON_ERROR));
        }

        public function post(string $url, string $body, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function download(string $url, string $destPath, array $headers = []): FetchResponse
        {
            $versions = "ID_VERSIUNE^COD^DESCRIERE\nG2008^2^Versiunea 2008\nG2025^3^Versiunea 2025\nG1998^0^Versiunea 1998\n";
            $caen = "SECTIUNEA^SUBSECTIUNEA^DIVIZIUNEA^GRUPA^CLASA^DENUMIRE^ID_VERSIUNE\n"
                . "A^^01^011^0111^Cultura cerealelor^G2008\n"
                . "A^^01^011^0111^Cultivarea cerealelor^G2025\n"
                . "C^^10^101^1011^Prelucrarea cărnii^G2008\n"
                . "A^^01^^^Agricultură (1998)^G1998\n";

            file_put_contents($destPath, stripos($url, 'versiune') !== false ? $versions : $caen);

            return new FetchResponse(200, '');
        }
    };
}

it('loads both CAEN revisions from N_CAEN, decoding the version, and keeps evidence', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, fakeOnrcCaen());

    $run = app(ImportCaenCodes::class)->import();

    expect($run->status)->toBe(RunStatus::Success)
        ->and($run->rows_written)->toBe(3)                 // the Versiunea 1998 row is skipped
        ->and(CaenCode::query()->count())->toBe(3);

    $rev2 = CaenCode::query()->where(['revision' => 'rev2', 'code' => '0111'])->sole();
    $rev3 = CaenCode::query()->where(['revision' => 'rev3', 'code' => '0111'])->sole();

    expect($rev2->revision)->toBe(CaenRevision::Rev2)
        ->and($rev2->label)->toBe('Cultura cerealelor')
        ->and($rev2->kind)->toBe('class')
        ->and($rev2->parent_code)->toBe('011')
        ->and($rev3->label)->toBe('Cultivarea cerealelor');

    expect(Storage::disk('companies-test')->allFiles('companies/datagov/onrc'))->not->toBeEmpty();
});

it('skips the load when N_CAEN is unchanged since the last success', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, fakeOnrcCaen());

    app(ImportCaenCodes::class)->import();
    $second = app(ImportCaenCodes::class)->import();

    expect($second->status)->toBe(RunStatus::SkippedUnchanged)
        ->and(SourceRun::query()->where('source', 'caen')->count())->toBe(2);
});
