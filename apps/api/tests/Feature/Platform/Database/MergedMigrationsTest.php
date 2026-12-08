<?php

declare(strict_types=1);

use App\Workspaces\MigrationTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Kern\Platform\Database\MergedMigrations;

/**
 * Migrations merged into one per table, in their final state, and the databases the old ones already built: those
 * keep their tables and forget the old names; one that ran only part of the old history is refused by name.
 */
uses(RefreshDatabase::class);

/** A package folder in miniature: `database/migrations/` with one merged migration, and its manifest. */
function mergedPackage(): string
{
    $root = storage_path('framework/testing/merged-' . bin2hex(random_bytes(4)));
    File::ensureDirectoryExists("{$root}/database/migrations");
    File::put("{$root}/database/" . MergedMigrations::MANIFEST, "<?php\n\nreturn ['2020_01_01_000000_old_one', '2020_01_02_000000_old_two'];\n");
    File::put("{$root}/database/migrations/2020_01_03_000000_merged.php", "<?php\n");

    return "{$root}/database/migrations/2020_01_03_000000_merged.php";
}

afterEach(function (): void {
    File::deleteDirectories(storage_path('framework/testing'));
});

function ranOld(string ...$names): void
{
    foreach ($names as $name) {
        DB::table('migrations')->insert(['migration' => $name, 'batch' => 1]);
    }
}

it('builds the table on a database the old migrations never touched', function (): void {
    expect(MergedMigrations::ranBefore(mergedPackage()))->toBeFalse();
});

it('builds nothing where every old migration ran, then forgets their names — and only theirs', function (): void {
    $file = mergedPackage();
    ranOld('2020_01_01_000000_old_one', '2020_01_02_000000_old_two', '2020_06_01_000000_someone_elses');

    expect(MergedMigrations::ranBefore($file))->toBeTrue();

    MergedMigrations::forget($file);

    expect(DB::table('migrations')->where('migration', 'like', '2020%')->pluck('migration')->all())
        ->toBe(['2020_06_01_000000_someone_elses']);
});

it('refuses a database that ran only part of the old history, naming what it lacks', function (): void {
    $file = mergedPackage();
    ranOld('2020_01_01_000000_old_one');

    expect(fn () => MergedMigrations::ranBefore($file))
        ->toThrow(RuntimeException::class, '2020_01_02_000000_old_two has not run. Update to the last release before the merge first');
});

it('refuses a package with no list of what it merged', function (): void {
    $file = mergedPackage();
    File::delete(dirname($file, 2) . '/' . MergedMigrations::MANIFEST);

    expect(fn () => MergedMigrations::ranBefore($file))->toThrow(RuntimeException::class, 'must list the migrations');
});

it('gives a table\'s leftover constraint names the ones a new installation has, once', function (): void {
    Schema::create('merged_probe', function (Blueprint $table): void {
        $table->uuid('id');
        $table->primary('id', 'merged_probe_old_pkey');
    });
    DB::statement('ALTER TABLE merged_probe RENAME CONSTRAINT merged_probe_pkey TO merged_probe_old_pkey');

    MergedMigrations::renameConstraints('merged_probe', ['merged_probe_old_pkey' => 'merged_probe_pkey']);
    MergedMigrations::renameConstraints('merged_probe', ['merged_probe_old_pkey' => 'merged_probe_pkey']);

    $names = DB::table('pg_constraint')->join('pg_class', 'pg_class.oid', '=', 'pg_constraint.conrelid')
        ->where('pg_class.relname', 'merged_probe')->where('contype', 'p')->pluck('conname')->all();

    expect($names)->toBe(['merged_probe_pkey']);
})->skip(fn (): bool => DB::connection()->getDriverName() !== 'pgsql', 'Postgres alone names constraints this way.');

/** @return array<string, list<string>> every merged package's migrations folder => the names it replaced */
function mergedManifests(): array
{
    $manifests = [];

    foreach (glob(base_path('../../packages/*/database/' . MergedMigrations::MANIFEST)) ?: [] as $manifest) {
        $replaced = require $manifest;
        $manifests[dirname($manifest) . '/migrations'] = array_values(array_map(strval(...), (array) $replaced));
    }

    return $manifests;
}

it('lists, for every merged package, only migrations that no longer exist — and forgets them last', function (): void {
    expect(mergedManifests())->not->toBeEmpty();

    foreach (mergedManifests() as $folder => $replaced) {
        $files = glob("{$folder}/*.php") ?: [];
        sort($files);
        $names = array_map(static fn (string $file): string => basename($file, '.php'), $files);
        $forgetting = array_values(array_filter($files, static fn (string $file): bool => str_contains(MigrationTables::code($file), 'MergedMigrations::forget(')));

        expect(array_intersect($replaced, $names))->toBe([], "{$folder}: lists a migration that still exists")
            ->and($forgetting)->toBe([end($files)], "{$folder}: one migration forgets, and it runs after every other");
    }
});

it('keeps every table a database the old migrations built, and forgets their names', function (): void {
    $replaced = array_merge(...array_values(mergedManifests()));
    DB::table('migrations')->insert(array_map(static fn (string $name): array => ['migration' => $name, 'batch' => 1], $replaced));
    $tables = Schema::getTableListing();

    foreach (mergedManifests() as $folder => $names) {
        foreach (glob("{$folder}/*.php") ?: [] as $file) {
            if (str_contains(MigrationTables::code($file), 'MergedMigrations::')) {
                $migration = require $file;
                assert($migration instanceof Migration && method_exists($migration, 'up'));
                $migration->up();
            }
        }
    }

    expect(Schema::getTableListing())->toBe($tables)
        ->and(DB::table('migrations')->whereIn('migration', $replaced)->count())->toBe(0);
});
