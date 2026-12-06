<?php

declare(strict_types=1);

use Kern\Companies\Contracts\HttpFetcher;
use Kern\Companies\Http\FetchResponse;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Reference\ImportReferences;
use Kern\Companies\Sources\Onrc\ImportCompanies;

/** A catalogue that lists nothing: every import finds no file to read. */
function emptyCatalogue(): HttpFetcher
{
    return new class () implements HttpFetcher {
        public function get(string $url, array $headers = []): FetchResponse
        {
            return new FetchResponse(200, '{"result":{"results":[]}}');
        }

        public function post(string $url, string $body, array $headers = []): FetchResponse
        {
            throw new RuntimeException('not used');
        }

        public function download(string $url, string $destPath, array $headers = []): FetchResponse
        {
            throw new RuntimeException('Nothing may be downloaded.');
        }
    };
}

it('refuses an import that builds on the reference data until it has loaded, naming what is missing', function (): void {
    app()->instance(HttpFetcher::class, emptyCatalogue());
    SourceRun::query()->create([
        'id' => (string) Str::orderedUuid(), 'source' => 'caen', 'status' => 'success', 'started_at' => now(), 'finished_at' => now(),
    ]);

    expect(fn () => app(ImportCompanies::class)->import())
        ->toThrow(RuntimeException::class, 'The reference data is not loaded yet (siruta, mf_payers): run companies:import-references first.');

    // Refused before anything was read, and on the screen as ONRC's failed run.
    expect(SourceRun::query()->where('source', 'onrc')->sole()->only(['status', 'message']))->toMatchArray([
        'message' => 'The reference data is not loaded yet (siruta, mf_payers): run companies:import-references first.',
    ])->and(SourceRun::query()->where('source', 'onrc')->sole()->status->value)->toBe('failed');
});

it('lets it run once each has loaded', function (): void {
    referencesLoaded();
    app()->instance(HttpFetcher::class, emptyCatalogue());

    // Past the guard: it fails on the empty catalogue instead.
    expect(fn () => app(ImportCompanies::class)->import())->toThrow(RuntimeException::class, 'No ONRC dataset');
});

it('tries every reference source even when one fails, then reports the first failure', function (): void {
    app()->instance(HttpFetcher::class, emptyCatalogue());

    expect(fn () => app(ImportReferences::class)->import())->toThrow(RuntimeException::class);

    expect(SourceRun::query()->where('status', 'failed')->pluck('source')->sort()->values()->all())
        ->toBe(['caen', 'mf_payers', 'siruta']);
});

it('is one command', function (): void {
    expect(array_keys(Artisan::all()))->toContain('companies:import-references')
        ->not->toContain('companies:import-siruta')
        ->not->toContain('companies:import-caen')
        ->not->toContain('companies:import-payers');
});

it('prints the refusal as the command output and fails, so a task screen shows why', function (): void {
    app()->instance(HttpFetcher::class, emptyCatalogue());

    $this->artisan('companies:import-onrc')
        ->expectsOutputToContain('The reference data is not loaded yet (siruta, caen, mf_payers): run companies:import-references first.')
        ->assertFailed();
});
