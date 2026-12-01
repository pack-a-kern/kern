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

it('returns null for a key it does not hold', function (): void {
    Storage::fake('companies-test');

    expect(app(ObjectStore::class)->get('nothing/here.json'))->toBeNull();
});
