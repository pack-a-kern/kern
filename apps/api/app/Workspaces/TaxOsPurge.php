<?php

declare(strict_types=1);

namespace App\Workspaces;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Filesystem\Factory as FilesystemFactory;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Kern\Documents\ObjectStore\ObjectKey;
use Kern\Investments\Services\IssuerProfiles;
use Kern\Notifications\Contracts\NoticeType;
use Kern\Notifications\Services\NoticeTypes;
use Kern\Platform\Access\Services\AccessCatalogue;
use Kern\Platform\Settings\Enums\SettingKey;
use Kern\TaxRomania\TaxOsTasks;
use RuntimeException;

/**
 * Everything TaxOS holds, deleted (ADR 0034 §3) — run by `kern:workspace:purge taxos`, in the one-off container
 * that loads a switched-off TaxOS for this alone.
 *
 * - **Its files** first, while its tables still say where they are: every document's files under
 *   `subjects/` in the object store and in quarantine, the source ledger under its prefix, the taxpayers'
 *   pictures and the issuers' logos, each by the path its row names. Never a disk's root: another workspace or
 *   the core may keep files on the same disk, so only what TaxOS owns is named, and a prefix that is empty or
 *   climbs out (`..`) is refused before anything is deleted.
 * - **Its tables** — those its packages' migrations create (`MigrationTables`) — dropped in one transaction with
 *   the audit trail's keys into `tax_subjects`, which are TaxOS's, and its rows in `migrations`, so switching it on
 *   again starts it from nothing. Dropped rather than rolled back: some of its migrations cannot be undone (they
 *   say so), and a purge is not an undo. Refused before anything is deleted if a table it would drop is also made
 *   outside TaxOS, or if any other key points into one. The taxpayers' data keys are in those tables: dropped,
 *   every encrypted field TaxOS wrote is unreadable for good.
 * - **What it left in the core's tables**: its permissions and every grant of them, its tasks' history, its
 *   settings, its notices and the switches people set for them.
 *
 * The audit chain's rows are not touched: it is append-only, and what was done while TaxOS existed stays said. A
 * file step that fails stops the purge with the tables still there, so running it again finishes it.
 */
final readonly class TaxOsPurge
{
    /** What the check counts — what an operator recognises — table by table. */
    private const array COUNTED = [
        'tax_subjects' => 'Taxpayers',
        'documents' => 'Documents',
        'financial_transactions' => 'Transactions',
        'statement_imports' => 'Statement imports',
        'ext_official_sources' => 'Legislation sources',
    ];

    /** The one key into TaxOS a table outside it may have: the audit trail's, which TaxOS adds and drops. */
    private const array AUDIT_TABLES = ['audit_chain_heads', 'audit_events'];

    private const string SAFE_PREFIX = '#^[A-Za-z0-9][A-Za-z0-9_.-]*(/[A-Za-z0-9][A-Za-z0-9_.-]*)*$#';

    public function __construct(
        private DatabaseManager $db,
        private Migrator $migrator,
        private FilesystemFactory $disks,
        private ConfigRepository $config,
        private AccessCatalogue $catalogue,
        private NoticeTypes $notices,
        private RemoveWorkspaceTraces $traces,
    ) {
    }

    /** @return list<array{string, int|string}> what would be deleted, for the operator to read before confirming */
    public function report(): array
    {
        $schema = $this->db->connection()->getSchemaBuilder();
        $rows = [];

        foreach (self::COUNTED as $table => $label) {
            $rows[] = [$label, $schema->hasTable($table) ? $this->db->table($table)->count() : 0];
        }

        foreach ($this->folders() as [$disk, $prefix]) {
            $rows[] = ["Files on disk {$disk}", "{$prefix}/…"];
        }

        $rows[] = ['Roles', implode(', ', $this->catalogue->rolesOwnedBy(Workspace::TaxOs->providers())) ?: 'none'];
        $rows[] = ['Settings', $this->settings()->count()];
        $rows[] = ['Notices', $this->db->table('notifications')->whereIn('type', $this->noticeKeys())->count()];

        return $rows;
    }

    /** @return list<string> what was done, line by line */
    public function purge(): array
    {
        // Read before anything is deleted: a prefix that is not safe, or a table or key TaxOS does not own alone,
        // stops the purge with nothing touched.
        $folders = $this->folders();
        $permissions = $this->permissions();
        $roles = $this->catalogue->rolesOwnedBy(Workspace::TaxOs->providers());
        $tables = $this->tables();
        $auditKeys = $this->auditKeysInto($tables);
        $done = [];

        foreach ($folders as [$disk, $prefix]) {
            $this->disks->disk($disk)->deleteDirectory($prefix);
            $done[] = "Files under {$prefix}/ deleted from disk {$disk}.";
        }

        $done[] = $this->deleteNamedFiles('tax_subjects', 'avatar_path', $this->config->string('avatars.disk'), 'taxpayer picture(s)');
        $done[] = $this->deleteNamedFiles('ext_issuer_profiles', 'logo_path', IssuerProfiles::LOGO_DISK, 'issuer logo(s)');

        $forgotten = $this->dropTables($tables, $auditKeys);
        $done[] = sprintf('%d table(s) dropped, %d migration(s) forgotten.', count($tables), $forgotten);

        $this->traces->remove($permissions, TaxOsTasks::all(), $roles);
        $done[] = sprintf('%d permission(s), %d role(s) and the history of %d task(s) removed.', count($permissions), count($roles), count(TaxOsTasks::all()));

        $done[] = sprintf('%d setting(s) removed.', $this->settings()->delete());

        $notices = $this->noticeKeys();
        $deleted = $this->db->table('notifications')->whereIn('type', $notices)->delete();
        $this->db->table('notification_preferences')->whereIn('type', $notices)->delete();
        $done[] = "{$deleted} notice(s) removed.";

        return $done;
    }

    /**
     * The folders TaxOS owns, disk by disk — refused whole if any is not one it can own alone.
     *
     * @return list<array{string, string}>
     */
    private function folders(): array
    {
        $folders = [
            [$this->config->string('objectstore.disk'), ObjectKey::ROOT],
            [$this->config->string('documents.quarantine_disk'), ObjectKey::ROOT],
            [$this->config->string('sources.storage.disk'), trim($this->config->string('sources.storage.prefix'), '/')],
        ];

        // The register's evidence folder, where the register is installed: never one of TaxOS's, nor inside one.
        // No prefix is the disk's root, which holds every folder.
        $registerPrefix = $this->config->get('companies.storage.prefix');
        $register = $this->config->get('companies.storage.disk') === null ? null
            : [$this->config->string('companies.storage.disk'), is_string($registerPrefix) ? trim($registerPrefix, '/') : ''];

        foreach ($folders as [$disk, $prefix]) {
            if (preg_match(self::SAFE_PREFIX, $prefix) !== 1 || in_array('..', explode('/', $prefix), true)
                || ($register !== null && $register[0] === $disk && self::nested($prefix, $register[1]))) {
                throw new RuntimeException("The folder \"{$prefix}\" on disk {$disk} is not one TaxOS can own alone (SOURCES_STORAGE_PREFIX?). Nothing was deleted.");
            }
        }

        return array_values(array_unique($folders, SORT_REGULAR));
    }

    /** Whether either folder is the other or holds it; the disk's root holds every folder. */
    private static function nested(string $a, string $b): bool
    {
        return $a === '' || $b === '' || $a === $b || str_starts_with("{$a}/", "{$b}/") || str_starts_with("{$b}/", "{$a}/");
    }

    /**
     * TaxOS's tables that exist — refused if any is also made outside TaxOS, which would make it not TaxOS's to drop.
     *
     * @return list<string>
     */
    private function tables(): array
    {
        $own = Workspace::TaxOs->migrationPaths();
        // Compared as real paths: a package names its folder from `__DIR__ . '/../database/migrations'`.
        $registered = array_filter(array_map(realpath(...), $this->migrator->paths()), is_string(...));
        $others = array_values(array_diff($registered, $own));
        $tables = MigrationTables::createdIn($own);
        $shared = array_intersect($tables, MigrationTables::createdIn([...$others, database_path('migrations')]));

        if ($shared !== []) {
            throw new RuntimeException('Not TaxOS\'s alone, so not dropped: ' . implode(', ', $shared) . '. Nothing was deleted.');
        }

        $existing = $this->db->connection()->getSchemaBuilder()->getTableListing(schemaQualified: false);
        $unknown = array_diff($existing, $tables, MigrationTables::createdIn([...$others, database_path('migrations')]), ['migrations']);

        // A table no migration is found to make — a form the reader does not know, or one made by hand — is
        // neither dropped nor left to fail the drop half way: the purge stops before it starts.
        if ($unknown !== []) {
            throw new RuntimeException('No migration is found to make ' . implode(', ', $unknown) . ': not purged. Nothing was deleted.');
        }

        return array_values(array_intersect($tables, $existing));
    }

    /**
     * The audit trail's keys into TaxOS's tables — and a refusal for any other key into them from outside, which
     * the migrations forbid (tests/Feature/Workspaces/NoKeyIntoAWorkspaceTest) and a hand-made schema could add.
     *
     * @param  list<string>  $tables
     * @return list<array{string, list<string>}> table and columns of each audit key
     */
    private function auditKeysInto(array $tables): array
    {
        $schema = $this->db->connection()->getSchemaBuilder();
        $keys = [];

        foreach (array_diff($schema->getTableListing(schemaQualified: false), $tables) as $table) {
            foreach ($schema->getForeignKeys($table) as $key) {
                if (! in_array($key['foreign_table'], $tables, true)) {
                    continue;
                }

                if (! in_array($table, self::AUDIT_TABLES, true)) {
                    throw new RuntimeException("{$table} has a key into TaxOS's {$key['foreign_table']}: not TaxOS's to drop. Nothing was deleted.");
                }

                $keys[] = [$table, $key['columns']];
            }
        }

        return $keys;
    }

    /**
     * One transaction: the audit keys, the tables, TaxOS's rows in `migrations`. Postgres drops the tables in one
     * statement, so the keys among them need no order — and RESTRICT, never CASCADE: a key not found above fails
     * the drop rather than going quietly with it.
     *
     * @param  list<string>  $tables
     * @param  list<array{string, list<string>}>  $auditKeys
     */
    private function dropTables(array $tables, array $auditKeys): int
    {
        $connection = $this->db->connection();
        $schema = $connection->getSchemaBuilder();

        return $schema->withoutForeignKeyConstraints(fn (): int => $connection->transaction(function () use ($connection, $schema, $tables, $auditKeys): int {
            foreach ($auditKeys as [$table, $columns]) {
                $schema->table($table, static function (Blueprint $blueprint) use ($columns): void {
                    $blueprint->dropForeign($columns);
                });
            }

            if ($tables !== [] && $connection->getDriverName() === 'pgsql') {
                $grammar = $connection->getQueryGrammar();
                $connection->statement('DROP TABLE ' . implode(', ', array_map($grammar->wrapTable(...), $tables)) . ' RESTRICT');
            } else {
                array_map($schema->dropIfExists(...), $this->childrenFirst($tables));
            }

            return $this->migrator->repositoryExists()
                ? $connection->table('migrations')->whereIn('migration', MigrationTables::migrationsIn(Workspace::TaxOs->migrationPaths()))->delete()
                : 0;
        }));
    }

    /**
     * The tables in an order each can be dropped in — none while another still has a key into it — for a database
     * that checks keys on every drop (SQLite, whose checks cannot be put off inside a transaction).
     *
     * @param  list<string>  $tables
     * @return list<string>
     */
    private function childrenFirst(array $tables): array
    {
        $schema = $this->db->connection()->getSchemaBuilder();
        $parents = [];

        foreach ($tables as $table) {
            $parents[$table] = array_diff(array_column($schema->getForeignKeys($table), 'foreign_table'), [$table]);
        }

        $order = [];

        while ($parents !== []) {
            $referenced = array_merge(...array_values($parents));
            $free = array_keys(array_filter($parents, static fn (array $_, string $table): bool => ! in_array($table, $referenced, true), ARRAY_FILTER_USE_BOTH));

            if ($free === []) {
                throw new RuntimeException('TaxOS\'s tables key into one another in a circle: drop them on Postgres, which drops them at once.');
            }

            $order = [...$order, ...$free];
            $parents = array_diff_key($parents, array_flip($free));
        }

        return $order;
    }

    /**
     * The permissions TaxOS's packages declared — as they declared them, so none is missed or named twice.
     *
     * @return list<string>
     */
    private function permissions(): array
    {
        $groups = $this->catalogue->groupsOwnedBy(Workspace::TaxOs->providers());

        if ($groups === []) {
            throw new RuntimeException('TaxOS declared no permissions: is it loaded (KERN_PURGE_WORKSPACE=taxos)? Nothing was deleted.');
        }

        return array_merge(...array_values($groups));
    }

    /** One file per row, by the path the row names — a bare file name, never a path that leaves the disk's folder. */
    private function deleteNamedFiles(string $table, string $column, string $disk, string $what): string
    {
        // Asked of the column, not only the table: a purge stopped half way, run again, may find the table with
        // the column its newest migration added already gone.
        if (! $this->db->connection()->getSchemaBuilder()->hasColumn($table, $column)) {
            return "No {$what} to delete.";
        }

        $paths = $this->db->table($table)->whereNotNull($column)->pluck($column)
            ->filter(static fn (mixed $path): bool => is_string($path) && $path !== '' && $path === basename($path))
            ->values()->all();

        $this->disks->disk($disk)->delete($paths);

        return count($paths) . " {$what} deleted.";
    }

    /** The settings that override a value of TaxOS's own configuration (`Workspace::ownsConfig()`). */
    private function settings(): Builder
    {
        $keys = array_filter(SettingKey::cases(), static fn (SettingKey $key): bool => Workspace::TaxOs->ownsConfig($key->configPath()));

        return $this->db->table('settings')->whereIn('key', array_map(static fn (SettingKey $key): string => $key->value, $keys));
    }

    /**
     * The kinds of notice TaxOS's packages registered.
     *
     * @return list<string>
     */
    private function noticeKeys(): array
    {
        return array_keys(array_filter($this->notices->all(), static fn (NoticeType $type): bool => Workspace::TaxOs->owns($type::class)));
    }
}
