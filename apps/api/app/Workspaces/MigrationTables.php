<?php

declare(strict_types=1);

namespace App\Workspaces;

/**
 * The tables a set of migration folders creates, read from the files (ADR 0034 §3, §5).
 *
 * The database cannot say which migration made a table, and that is the question a workspace's purge and the
 * rule that no key crosses into a workspace both ask. So the code is read: every `Schema::create('…')` and SQL
 * `CREATE TABLE` — the only two ways the migrations make a table, each in its final state and under its final name
 * since they were merged. Comments are stripped first, since they name tables in prose.
 *
 * Reading code can miss a form it does not know — a table made some other way — so whoever relies on it checks the result
 * against the database: a table no migration is found to make is refused, never guessed at (`TaxOsPurge`).
 */
final class MigrationTables
{
    private const string CREATED = "/Schema::create\\(\\s*'([a-z0-9_]+)'/";

    // A table made in SQL, where the schema builder has no word for what it needs (a vector column).
    private const string CREATED_IN_SQL = '/CREATE TABLE\\s+(?:IF NOT EXISTS\\s+)?"?([a-z0-9_]+)"?\\s*\\(/i';

    /**
     * @param  list<string>  $paths  migration folders
     * @return list<string>
     */
    public static function createdIn(array $paths): array
    {
        $tables = [];

        foreach (self::files($paths) as $file) {
            $code = self::code($file);

            foreach ([self::CREATED, self::CREATED_IN_SQL] as $pattern) {
                preg_match_all($pattern, $code, $found);
                $tables = [...$tables, ...$found[1]];
            }
        }

        return array_values(array_unique($tables));
    }

    /**
     * The migrations in these folders, by the name the `migrations` table records them under.
     *
     * @param  list<string>  $paths
     * @return list<string>
     */
    public static function migrationsIn(array $paths): array
    {
        return array_map(static fn (string $file): string => basename($file, '.php'), self::files($paths));
    }

    /** A migration's code without its comments. */
    public static function code(string $file): string
    {
        return (string) preg_replace('#/\*.*?\*/|//[^\n]*#s', '', (string) file_get_contents($file));
    }

    /**
     * @param  list<string>  $paths
     * @return list<string>
     */
    private static function files(array $paths): array
    {
        $files = [];

        foreach ($paths as $path) {
            $files = [...$files, ...(glob(rtrim($path, '/') . '/*.php') ?: [])];
        }

        return $files;
    }
}
