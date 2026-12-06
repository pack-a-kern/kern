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

/** N_VERSIUNE_CAEN as the register publishes it: a BOM, `COD^DESCRIERE`, one line per edition. */
function caenVersions(): string
{
    return "\u{FEFF}COD^DESCRIERE\n0^Versiunea 1998\n1^Versiunea 2003\n2^Versiunea 2008\n3^Versiunea 2025\n";
}

/** N_CAEN as published: the edition by its code, and an empty level written as spaces, not as nothing. */
function caenCodes(): string
{
    return "\u{FEFF}SECTIUNEA^SUBSECTIUNEA^DIVIZIUNEA^GRUPA^CLASA^DENUMIRE^VERSIUNE_CAEN\n"
        . "A^^01^011^0111^Cultura cerealelor^0\n"                               // 1998: not kept
        . "A^^01^011^0111^Cultura cerealelor^2\n"
        . "A^  ^01^011^0111^Cultivarea cerealelor^3\n"
        . "C^  ^10^101^1011^Prelucrarea cărnii^2\n"
        . "E^  ^38^381^    ^Colectarea deșeurilor^3\n";                        // a group: no class
}

/** A fetcher that answers the CKAN search with a catalogue and each download with its file's bytes. */
function fakeOnrcCaen(?string $caen = null): HttpFetcher
{
    return new class ($caen) implements HttpFetcher {
        public function __construct(private ?string $caen)
        {
        }

        public function get(string $url, array $headers = []): FetchResponse
        {
            // N_CAEN and N_VERSIUNE_CAEN live together in the companion "Nomenclatoare…" dataset.
            return new FetchResponse(200, json_encode(['result' => ['results' => [[
                'id' => 'ds-nom', 'title' => 'Nomenclatoare utilizate în decodificarea stării firmei', 'metadata_modified' => '2026-05-06T00:00:00', 'organization' => ['name' => 'onrc'],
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
            file_put_contents($destPath, stripos($url, 'versiune') !== false ? caenVersions() : ($this->caen ?? caenCodes()));

            return new FetchResponse(200, '');
        }
    };
}

it('loads both CAEN revisions from N_CAEN, decoding the version, and keeps evidence', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, fakeOnrcCaen());

    $run = app(ImportCaenCodes::class)->import();

    expect($run->status)->toBe(RunStatus::Success)
        ->and($run->rows_written)->toBe(4)                 // the Versiunea 1998 row is skipped
        ->and(CaenCode::query()->count())->toBe(4);

    $rev2 = CaenCode::query()->where(['revision' => 'rev2', 'code' => '0111'])->sole();
    $rev3 = CaenCode::query()->where(['revision' => 'rev3', 'code' => '0111'])->sole();

    expect($rev2->revision)->toBe(CaenRevision::Rev2)
        ->and($rev2->label)->toBe('Cultura cerealelor')
        ->and($rev2->kind)->toBe('class')
        ->and($rev2->parent_code)->toBe('011')
        ->and($rev3->label)->toBe('Cultivarea cerealelor')
        ->and(CaenCode::query()->where(['revision' => 'rev3', 'code' => '381'])->sole()->kind)->toBe('group');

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

it('fails, rather than reporting an empty success, when no row can be read', function (): void {
    Storage::fake('companies-test');
    // An edition column renamed: every row would otherwise be skipped in silence.
    app()->instance(HttpFetcher::class, fakeOnrcCaen("SECTIUNEA^SUBSECTIUNEA^DIVIZIUNEA^GRUPA^CLASA^DENUMIRE^EDITIE\nA^^01^011^0111^Cultura cerealelor^2\n"));

    expect(fn () => app(ImportCaenCodes::class)->import())->toThrow(RuntimeException::class, 'VERSIUNE_CAEN')
        ->and(SourceRun::query()->where('source', 'caen')->sole()->status)->toBe(RunStatus::Failed)
        ->and(CaenCode::query()->count())->toBe(0);
});
