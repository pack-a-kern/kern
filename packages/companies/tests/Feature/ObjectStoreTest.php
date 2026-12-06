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
