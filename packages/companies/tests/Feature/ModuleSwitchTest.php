<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Kern\Companies\CompaniesModule;
use Kern\Companies\Contracts\ObjectStore;
use Kern\Companies\Enums\RunStatus;
use Kern\Companies\Events\ModulePurged;
use Kern\Companies\Models\SourceRun;

/*
 * The module switch (ADR 0033 §3): strict at boot, and the purge that removes a switched-off module — its tables
 * through its own migrations, its evidence files, then an event for the installation to clear what it joined.
 */

function switchedOff(): void
{
    config(['companies.enabled' => false]);
    app()->instance(CompaniesModule::class, new CompaniesModule(false));
}

it('refuses a missing or malformed switch by name', function (mixed $value): void {
    config(['companies.enabled' => $value]);

    expect(fn () => CompaniesModule::read(config()))->toThrow(InvalidArgumentException::class, 'COMPANIES_ENABLED must be true or false.');
})->with([null, 'yes', 1]);

it('reads the switch as a boolean', function (): void {
    config(['companies.enabled' => false]);

    expect(CompaniesModule::read(config())->enabled)->toBeFalse();
});

it('refuses to purge while the module is on', function (): void {
    $this->artisan('companies:purge', ['--confirmed' => true])->assertFailed();

    expect(Schema::hasTable('companies_plans'))->toBeTrue();
});

it('reports what would be deleted, and refuses while an import runs', function (): void {
    SourceRun::query()->create(['source' => 'onrc', 'status' => RunStatus::Running, 'started_at' => now()]);

    $this->artisan('companies:purge', ['--check' => true])->assertFailed();

    SourceRun::query()->update(['status' => RunStatus::Success, 'finished_at' => now()]);
    $this->artisan('companies:purge', ['--check' => true])->assertSuccessful();
});

it('asks for the confirmation unless it was given, and changes nothing without it', function (): void {
    switchedOff();

    $this->artisan('companies:purge')
        ->expectsQuestion('Type "delete companies" to delete every table, row and evidence file of the companies module', 'no')
        ->assertFailed();

    expect(Schema::hasTable('ext_companies'))->toBeTrue();
});

it('drops every table of the module and its evidence, and says so to the installation', function (): void {
    Storage::fake('companies-test');
    Event::fake([ModulePurged::class]);
    $path = tempnam(sys_get_temp_dir(), 'purge');
    file_put_contents($path, 'evidence');
    app(ObjectStore::class)->putFile('datagov/x/file.csv', $path);
    unlink($path);
    switchedOff();

    $this->artisan('companies:purge', ['--confirmed' => true])->assertSuccessful();

    expect(Schema::hasTable('ext_companies'))->toBeFalse()
        ->and(Schema::hasTable('companies_plans'))->toBeFalse()
        ->and(Schema::hasTable('companies_api_keys'))->toBeFalse()
        ->and(Storage::disk('companies-test')->allFiles())->toBe([]);

    Event::assertDispatched(ModulePurged::class, static fn (ModulePurged $event): bool => in_array('companies_plans', $event->tables, true)
        && $event->evidenceObjects === 1);
});
