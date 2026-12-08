<?php

declare(strict_types=1);

use App\Workspaces\LoadedWorkspaces;
use App\Workspaces\TaxOsPurge;
use Illuminate\Config\Repository;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\PendingCommand;
use Kern\Operations\Models\ScheduledTask;
use Kern\TaxRomania\Subjects\Models\TaxSubject;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * Deleting a switched-off workspace (ADR 0034 §3): only from the one container that loads it for this, and only
 * what it owns — its tables, its files, its permissions, its tasks, its settings — never the core's or the other
 * workspace's, and nothing at all when anything it would delete is not clearly its own.
 *
 * The suite loads TaxOS (phpunit.xml), so the purge itself is run as a service here; the command's refusals are
 * the part that depends on how the process was started. All of it inside the test's transaction.
 */
uses(RefreshDatabase::class);

/** A process started as `make workspace-purge NAME=…` starts it: the workspace off, and loaded to be purged. */
function loadedToPurge(string $installed, ?string $purging): void
{
    app()->instance(LoadedWorkspaces::class, LoadedWorkspaces::read(
        new Repository(['workspaces' => ['installed' => $installed, 'purging' => $purging]]),
        inPurgeCommand: true,
    ));
}

/** Every disk TaxOS writes to, faked — with a file of someone else's on each, which must survive. */
function fakeTaxOsDisks(): void
{
    config([
        'objectstore.disk' => 'purge-objects',
        'documents.quarantine_disk' => 'purge-quarantine',
        'sources.storage.disk' => 'purge-objects',
        'sources.storage.prefix' => 'sources',
        'avatars.disk' => 'purge-avatars',
    ]);

    foreach (['purge-objects', 'purge-quarantine', 'purge-avatars', 'issuer_logos'] as $disk) {
        Storage::fake($disk)->put('companies/kept.txt', 'not TaxOS\'s');
    }
}

it('refuses unless the process was started to purge that workspace', function (string $installed, ?string $purging): void {
    loadedToPurge($installed, $purging);

    /** @var PendingCommand $run */
    $run = $this->artisan('kern:workspace:purge', ['workspace' => 'taxos', '--check' => true]);
    $run->expectsOutputToContain('make workspace-purge NAME=taxos')
        ->assertFailed();
})->with(['not loaded' => ['companies', null], 'the other one' => ['taxos', 'companies']]);

it('refuses a workspace that does not exist', function (): void {
    /** @var PendingCommand $run */
    $run = $this->artisan('kern:workspace:purge', ['workspace' => 'payroll']);
    $run->assertFailed();
});

it('deletes nothing until the operator types the confirmation', function (): void {
    loadedToPurge('companies', 'taxos');
    fakeTaxOsDisks();
    Storage::disk('purge-objects')->put('subjects/s/documents/d/original.enc', 'x');

    /** @var PendingCommand $run */
    $run = $this->artisan('kern:workspace:purge', ['workspace' => 'taxos']);
    $run->expectsQuestion('Type "delete taxos" to delete every table, row and file of taxos', 'yes')
        ->assertFailed();

    expect(Schema::hasTable('tax_subjects'))->toBeTrue()
        ->and(Storage::disk('purge-objects')->exists('subjects/s/documents/d/original.enc'))->toBeTrue();
});

it('deletes what TaxOS holds, and nothing that is not its own', function (): void {
    Artisan::call('kern:access:sync');
    fakeTaxOsDisks();

    $subject = TaxSubject::factory()->create();
    $subject->saveAvatar('picture.webp', now());
    $subject->save();
    Storage::disk('purge-avatars')->put('picture.webp', 'x');
    Storage::disk('purge-avatars')->put('a-user.webp', 'x');
    Storage::disk('purge-objects')->put("subjects/{$subject->id}/documents/d/original.enc", 'x');
    Storage::disk('purge-quarantine')->put("subjects/{$subject->id}/documents/d/parts/p/original.enc", 'x');
    Storage::disk('purge-objects')->put('sources/bnr/abc', 'x');
    ScheduledTask::query()->create(['key' => 'fx.import_daily', 'enabled' => false]);
    DB::table('settings')->insert(['key' => 'legislation.portal_pages', 'is_secret' => false, 'value_plain' => '3', 'created_at' => now(), 'updated_at' => now()]);
    foreach (['fx.currencies', 'spv.challenge_ttl_seconds', 'documents.max_pages', 'ai.enabled', 'browser_worker.timeout_seconds'] as $key) {
        DB::table('settings')->insert(['key' => $key, 'is_secret' => false, 'value_plain' => '1', 'created_at' => now(), 'updated_at' => now()]);
    }
    DB::table('notifications')->insert(['id' => (string) Str::uuid(), 'type' => 'deposit-maturity', 'notifiable_type' => 'user', 'notifiable_id' => (string) Str::uuid(), 'data' => '{}', 'created_at' => now(), 'updated_at' => now()]);

    app(TaxOsPurge::class)->purge();

    expect(Schema::hasTable('tax_subjects'))->toBeFalse()
        ->and(Schema::hasTable('documents'))->toBeFalse()
        ->and(Schema::hasTable('ext_official_sources'))->toBeFalse()
        ->and(DB::table('migrations')->where('migration', 'like', '%create_tax_subjects_table')->exists())->toBeFalse()
        // The core's and the register's stay, the audit trail with them.
        ->and(Schema::hasTable('users'))->toBeTrue()
        ->and(Schema::hasTable('audit_events'))->toBeTrue()
        ->and(Schema::hasTable('ext_companies'))->toBeTrue()
        ->and(collect(Schema::getForeignKeys('audit_events'))->pluck('foreign_table')->all())->toBe(['users'])
        ->and(Permission::query()->whereIn('name', ['fiscal.parameters.view', 'documents.view', 'spv.connect'])->exists())->toBeFalse()
        ->and(Permission::query()->where('name', 'companies.view')->exists())->toBeTrue()
        // The roles only TaxOS made go; the core's stay, with what TaxOS had given them taken back.
        ->and(Role::query()->orderBy('name')->pluck('name')->all())->toBe(['ADMIN', 'SUPER_ADMIN'])
        ->and(Role::findByName('ADMIN')->permissions->pluck('name')->all())->not->toContain('documents.view')
        ->and(ScheduledTask::query()->where('key', 'fx.import_daily')->exists())->toBeFalse()
        // Its settings found by the configuration they override, not by a list: the AI provider and the browser
        // worker are the core's, and stay.
        ->and(DB::table('settings')->orderBy('key')->pluck('key')->all())->toBe(['ai.enabled', 'browser_worker.timeout_seconds'])
        ->and(DB::table('notifications')->count())->toBe(0);

    foreach (['purge-objects', 'purge-quarantine', 'purge-avatars'] as $disk) {
        expect(Storage::disk($disk)->allFiles('subjects'))->toBe([])
            ->and(Storage::disk($disk)->exists('companies/kept.txt'))->toBeTrue();
    }

    expect(Storage::disk('purge-objects')->allFiles('sources'))->toBe([])
        ->and(Storage::disk('purge-avatars')->exists('picture.webp'))->toBeFalse()
        ->and(Storage::disk('purge-avatars')->exists('a-user.webp'))->toBeTrue();
});

it('refuses a folder TaxOS cannot own alone, before deleting anything', function (string $prefix): void {
    fakeTaxOsDisks();
    config(['sources.storage.prefix' => $prefix]);
    Storage::disk('purge-objects')->put('subjects/s/documents/d/original.enc', 'x');

    expect(fn () => app(TaxOsPurge::class)->purge())->toThrow(RuntimeException::class, 'Nothing was deleted')
        ->and(Schema::hasTable('tax_subjects'))->toBeTrue()
        ->and(Storage::disk('purge-objects')->exists('subjects/s/documents/d/original.enc'))->toBeTrue();
})->with(['the disk\'s root' => '', 'a climb out' => '../x', 'a climb inside' => 'sources/../..']);

it('refuses a folder of TaxOS\'s that is the register\'s, or holds it', function (string $registerPrefix): void {
    fakeTaxOsDisks();
    config(['companies.storage.disk' => 'purge-objects', 'companies.storage.prefix' => $registerPrefix]);

    expect(fn () => app(TaxOsPurge::class)->purge())->toThrow(RuntimeException::class, 'Nothing was deleted')
        ->and(Schema::hasTable('tax_subjects'))->toBeTrue();
})->with(['the same' => 'sources', 'inside it' => 'sources/companies', 'around it' => '', 'around subjects' => '/']);

it('refuses a table no migration is found to make, or a key into TaxOS from outside it', function (): void {
    fakeTaxOsDisks();
    Storage::disk('purge-objects')->put('subjects/s/documents/d/original.enc', 'x');

    Schema::create('made_by_hand', function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->foreignUuid('subject_id')->constrained('tax_subjects');
    });

    expect(fn () => app(TaxOsPurge::class)->purge())->toThrow(RuntimeException::class, 'made_by_hand')
        ->and(Schema::hasTable('tax_subjects'))->toBeTrue()
        ->and(Storage::disk('purge-objects')->exists('subjects/s/documents/d/original.enc'))->toBeTrue();
});

it('reports what would be deleted, and deletes nothing', function (): void {
    fakeTaxOsDisks();
    TaxSubject::factory()->create();

    $report = collect(app(TaxOsPurge::class)->report())->mapWithKeys(fn (array $row): array => [$row[0] => $row[1]]);

    expect($report['Taxpayers'])->toBe(1)
        ->and($report['Files on disk purge-objects'])->toBe('sources/…')
        ->and(Schema::hasTable('tax_subjects'))->toBeTrue();
});
