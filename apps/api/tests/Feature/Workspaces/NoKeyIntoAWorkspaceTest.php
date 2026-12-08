<?php

declare(strict_types=1);

use App\Workspaces\MigrationTables;

/**
 * No table outside a workspace has a foreign key into it (ADR 0034 §5).
 *
 * A workspace is removed by resetting its own migrations. A key from the core, or from the other workspace, into
 * one of its tables would block that drop — or, dropped by hand, be a schema the migrations no longer describe.
 * So each workspace's tables are named from its packages' migrations (`MigrationTables`), and every other one is
 * read for a key into one: `->on('…')`, `constrained('…')`, or the tenant table (`Tenancy::addColumn`,
 * `tenancy.table`), which is TaxOS's `tax_subjects`.
 *
 * Read from the files, not the database: the database cannot say which migration added a key, and that is the
 * whole question. The files are read where they are, as `TrimmedServiceEnvironmentsTest` does.
 */
const WORKSPACE_PACKAGES = [
    'taxos' => ['documents', 'investments', 'legislation', 'tax-romania'],
    'companies' => ['companies'],
];

const CORE_PACKAGES = ['audit', 'notifications', 'operations', 'platform'];

// A key written either way: `->foreign(…)->references(…)->on('t')`, or `->foreignUuid(…)->constrained('t')`.
const KEY_TARGET = "/(?:->on|constrained)\\(\\s*'([a-z0-9_]+)'/";

/** @return list<string> */
function migrationsOf(string $package): array
{
    $files = glob(base_path("../../packages/{$package}/database/migrations/*.php"));

    return $files === false ? [] : $files;
}

/** @return list<string> */
function tablesCreatedBy(string ...$packages): array
{
    return MigrationTables::createdIn(array_values(array_map(static fn (string $package): string => base_path("../../packages/{$package}/database/migrations"), $packages)));
}

/** @return array<string, list<string>> the tables each migration file keys into */
function keysIn(string ...$packages): array
{
    $keys = [];

    foreach ($packages as $package) {
        foreach (migrationsOf($package) as $file) {
            // Comments name tables in prose; only the code adds keys.
            $code = MigrationTables::code($file);
            preg_match_all(KEY_TARGET, $code, $targets);
            $keys[$package . '/' . basename($file)] = [
                ...$targets[1],
                // The tenant table, by its helper or its configuration key: TaxOS's `tax_subjects`.
                ...(str_contains($code, 'Tenancy::addColumn') || str_contains($code, 'tenancy.table') ? ['tax_subjects'] : []),
            ];
        }
    }

    return $keys;
}

beforeEach(function (): void {
    if (! is_dir(base_path('../../packages/platform'))) {
        $this->markTestSkipped('The packages are not visible here (only apps/api is mounted); CI checks them.');
    }
});

it('finds the tables of each workspace', function (): void {
    expect(tablesCreatedBy(...WORKSPACE_PACKAGES['taxos']))->toContain('tax_subjects', 'documents', 'ext_official_sources')
        ->and(tablesCreatedBy(...WORKSPACE_PACKAGES['companies']))->toContain('ext_companies', 'ext_company_source_runs');
});

it('has no key from outside a workspace into its tables', function (string $workspace): void {
    $tables = tablesCreatedBy(...WORKSPACE_PACKAGES[$workspace]);
    $outside = [...CORE_PACKAGES, ...array_merge(...array_values(array_diff_key(WORKSPACE_PACKAGES, [$workspace => true])))];

    $offending = [];

    foreach (keysIn(...$outside) as $migration => $targets) {
        foreach (array_intersect($targets, $tables) as $table) {
            $offending[] = "{$migration} → {$table}";
        }
    }

    expect($offending)->toBe([]);
})->with(array_keys(WORKSPACE_PACKAGES));

it('reads a key written either way', function (): void {
    $code = "\$t->foreign('a')->references('id')->on('tax_subjects'); \$t->foreignUuid('b')->constrained('documents');";

    preg_match_all(KEY_TARGET, $code, $targets);

    expect($targets[1])->toBe(['tax_subjects', 'documents']);
});

/**
 * A setting belongs to TaxOS when the config file it overrides ships in a TaxOS package, and TaxOS's purge deletes
 * it (`Workspace::ownsConfig()`). A file of the same path in the core or Companies would make one of theirs TaxOS's.
 */
it('ships no config file in a TaxOS package that the core or Companies also ships', function (): void {
    $paths = static function (string ...$packages): array {
        $found = [];

        foreach ($packages as $package) {
            $root = base_path("../../packages/{$package}/config");

            foreach (glob("{$root}/{,*/}*.php", GLOB_BRACE) ?: [] as $file) {
                $found[] = substr($file, strlen($root) + 1);
            }
        }

        return $found;
    };

    expect(array_values(array_intersect($paths(...WORKSPACE_PACKAGES['taxos']), $paths(...CORE_PACKAGES, ...WORKSPACE_PACKAGES['companies']))))
        ->toBe([])
        ->and($paths(...CORE_PACKAGES))->toContain('ai/providers.php');
});
