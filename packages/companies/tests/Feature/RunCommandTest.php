<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Models\TerritorialUnit;

// sirutaFetcher() is defined in ImportSirutaTest and shared across the suite.

it('the watcher advances the enabled source', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, sirutaFetcher());

    $this->artisan('companies:run')->assertSuccessful();

    expect(TerritorialUnit::query()->count())->toBe(14);
});

it('--only runs just the named source', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, sirutaFetcher());

    $this->artisan('companies:run', ['--only' => 'siruta'])->assertSuccessful();

    expect(TerritorialUnit::query()->count())->toBe(14);
});

it('does nothing for a source that is not a scheduled runner', function (): void {
    Storage::fake('companies-test');
    app()->instance(HttpFetcher::class, sirutaFetcher());

    $this->artisan('companies:run', ['--only' => 'anaf'])->assertSuccessful();

    expect(TerritorialUnit::query()->count())->toBe(0);
});
