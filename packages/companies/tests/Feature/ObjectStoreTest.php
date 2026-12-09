<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Kern\Companies\Contracts\ObjectStore;

/** What the store holds under the key, read back through its stream. */
function readBack(string $key): ?string
{
    $stream = app(ObjectStore::class)->readStream($key);

    if ($stream === null) {
        return null;
    }

    $bytes = (string) stream_get_contents($stream);
    fclose($stream);

    return $bytes;
}

it('streams a local file into the store as evidence, under the configured disk and prefix', function (): void {
    Storage::fake('companies-test');

    $local = tempnam(sys_get_temp_dir(), 'cmp');
    file_put_contents($local, 'SIRUTA;DENLOC\n10;JUDETUL ALBA');

    $store = app(ObjectStore::class);
    $key = $store->putFile('datagov/siruta/res-1/siruta.csv', $local);

    expect($key)->toBe('datagov/siruta/res-1/siruta.csv')
        ->and(readBack('datagov/siruta/res-1/siruta.csv'))->toBe('SIRUTA;DENLOC\n10;JUDETUL ALBA');

    Storage::disk('companies-test')->assertExists('companies/datagov/siruta/res-1/siruta.csv');
    @unlink($local);
});

it('fails clearly when the local evidence file cannot be opened', function (): void {
    Storage::fake('companies-test');

    expect(fn () => app(ObjectStore::class)->putFile('x/y.csv', '/no/such/file.csv'))
        ->toThrow(RuntimeException::class);
});

it('returns null for a key it does not hold', function (): void {
    Storage::fake('companies-test');

    expect(app(ObjectStore::class)->readStream('nothing/here.json'))->toBeNull();
});

it('refuses a key that climbs out of its folder, and reads none back', function (string $key): void {
    Storage::fake('companies-test');
    $local = tempnam(sys_get_temp_dir(), 'ev');
    file_put_contents($local, 'x');

    expect(fn () => app(ObjectStore::class)->putFile($key, $local))->toThrow(InvalidArgumentException::class)
        ->and(app(ObjectStore::class)->readStream($key))->toBeNull()
        ->and(Storage::disk('companies-test')->allFiles())->toBe([]);

    unlink($local);
})->with([
    'parent' => 'datagov/onrc/../../x/f.csv',
    'in the middle' => 'a/../b',
    'dot' => 'datagov/./f.csv',
    'empty segment' => 'datagov//f.csv',
    'leading slash' => '/datagov/f.csv',
    'backslash' => 'datagov\\..\\f.csv',
    'control character' => "datagov/f\n.csv",
]);

it('refuses to tidy copies under a file name that is not one plain segment', function (): void {
    Storage::fake('companies-test');
    $disk = Storage::disk('companies-test');
    $disk->put('companies/other/victim.csv', 'kept');

    expect(fn () => app(ObjectStore::class)->keepNewest('datagov/onrc', '../../../other/victim.csv', 1, 'datagov/onrc/r1/od.csv'))
        ->toThrow(InvalidArgumentException::class)
        ->and($disk->exists('companies/other/victim.csv'))->toBeTrue();
});

it('never deletes the copy just stored, nor one written after it by another import', function (): void {
    Storage::fake('companies-test');
    $disk = Storage::disk('companies-test');

    foreach (['old' => 300, 'mine' => 200, 'theirs' => 100] as $id => $age) {
        $disk->put("companies/datagov/onrc/{$id}/od.csv", $id);
        touch($disk->path("companies/datagov/onrc/{$id}/od.csv"), time() - $age);
    }

    // Keeping one, as an import that stored "mine" while another stored "theirs" a moment later.
    $deleted = app(ObjectStore::class)->keepNewest('datagov/onrc', 'od.csv', 1, 'datagov/onrc/mine/od.csv');

    expect($deleted)->toBe(['datagov/onrc/old/od.csv'])
        ->and($disk->exists('companies/datagov/onrc/mine/od.csv'))->toBeTrue()
        ->and($disk->exists('companies/datagov/onrc/theirs/od.csv'))->toBeTrue();
});
