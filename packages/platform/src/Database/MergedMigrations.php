<?php

declare(strict_types=1);

namespace Kern\Platform\Database;

use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * A package's migrations, merged into one per table in its final state — and a database the old ones already built.
 *
 * Each package keeps, beside its `migrations/` folder, `merged-migrations.php`: the names of the migrations the
 * merged ones replaced. A database where all of them ran already has every table in its final shape, so a merged
 * migration there creates nothing (`ranBefore()`), and the package's last one forgets the old names (`forget()`).
 * A database where only some ran stopped part way through the old history: it is refused, by name, rather than
 * guessed at — it is brought up to the last release before the merge first, then to this one.
 */
final class MergedMigrations
{
    /** The file beside a package's `migrations/` folder that names what its merged migrations replaced. */
    public const string MANIFEST = 'merged-migrations.php';

    /**
     * Whether the migrations this one replaced already built its table — `$file` is the merged migration's own
     * `__FILE__`, and the answer is the package's, whichever of its merged migrations asks.
     */
    public static function ranBefore(string $file): bool
    {
        $replaced = self::replaced($file);
        $ran = DB::table('migrations')->whereIn('migration', $replaced)->pluck('migration')->map(static fn (mixed $name): string => is_string($name) ? $name : '')->all();

        if ($ran === []) {
            return false;
        }

        $missing = array_diff($replaced, $ran);

        if ($missing !== []) {
            throw new RuntimeException(sprintf(
                'This database ran only part of the migrations merged in %s: %s has not run. Update to the last release before the merge first, then to this one.',
                dirname($file, 2),
                reset($missing),
            ));
        }

        return true;
    }

    /** The old names, once the package's merged migrations have all run: `migrate:status` then lists what exists. */
    public static function forget(string $file): void
    {
        DB::table('migrations')->whereIn('migration', self::replaced($file))->delete();
    }

    /**
     * Gives constraints the names a new installation's have, on a database the old migrations built — names a
     * table kept from before it was renamed. Postgres alone names them (`NOT NULL` included, since 18); one already
     * renamed is skipped, so running it twice changes nothing.
     *
     * @param  array<string, string>  $names  old name => new name
     */
    public static function renameConstraints(string $table, array $names): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        foreach ($names as $from => $to) {
            $exists = DB::table('pg_constraint')
                ->join('pg_class', 'pg_class.oid', '=', 'pg_constraint.conrelid')
                ->where('pg_class.relname', $table)
                ->whereRaw('pg_class.relnamespace = current_schema()::regnamespace')
                ->where('pg_constraint.conname', $from)
                ->exists();

            if ($exists) {
                $grammar = DB::connection()->getQueryGrammar();
                DB::statement(sprintf('ALTER TABLE %s RENAME CONSTRAINT %s TO %s', $grammar->wrapTable($table), $grammar->wrap($from), $grammar->wrap($to)));
            }
        }
    }

    /** @return list<string> */
    private static function replaced(string $file): array
    {
        $manifest = dirname($file, 2) . '/' . self::MANIFEST;
        $replaced = is_file($manifest) ? require $manifest : null;

        if (! is_array($replaced) || $replaced === [] || ! array_is_list($replaced)) {
            throw new RuntimeException("{$manifest} must list the migrations the merged ones replaced.");
        }

        return array_map(strval(...), $replaced);
    }
}
