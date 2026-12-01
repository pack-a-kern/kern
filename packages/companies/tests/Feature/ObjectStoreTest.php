<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Kern\Companies\Contracts\ObjectStore;

it('writes and reads raw evidence under the configured disk and prefix', function (): void {
    Storage::fake('companies-test');

    $store = app(ObjectStore::class);
    $key = $store->put('elicitatie/2020/day-1.json', '{"items":[]}');

    expect($key)->toBe('elicitatie/2020/day-1.json')
        ->and($store->exists('elicitatie/2020/day-1.json'))->toBeTrue()
        ->and($store->get('elicitatie/2020/day-1.json'))->toBe('{"items":[]}');

    Storage::disk('companies-test')->assertExists('companies/elicitatie/2020/day-1.json');
});

it('streams a local file into the store as evidence', function (): void {
    Storage::fake('companies-test');

    $local = tempnam(sys_get_temp_dir(), 'cmp');
    file_put_contents($local, 'SIRUTA;DENLOC\n10;JUDETUL ALBA');

    $store = app(ObjectStore::class);
    $key = $store->putFile('datagov/siruta/res-1/siruta.csv', $local);

    expect($key)->toBe('datagov/siruta/res-1/siruta.csv')
        ->and($store->get('datagov/siruta/res-1/siruta.csv'))->toBe('SIRUTA;DENLOC\n10;JUDETUL ALBA');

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

    expect(app(ObjectStore::class)->get('nothing/here.json'))->toBeNull();
});
