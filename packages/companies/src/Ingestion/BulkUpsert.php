<?php

declare(strict_types=1);

namespace Kern\Companies\Ingestion;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

/**
 * Writes a batch of rows into a table — inserting new keys, updating existing ones — for the bulk imports,
 * which write the national registers in the tens of millions of rows.
 *
 * On Postgres the batch is copied into a {@see StagingTable} and merged with one
 * `INSERT … SELECT … ON CONFLICT DO UPDATE` (or `DO NOTHING`): a single statement per batch, no bound
 * parameters, which lets a batch be tens of thousands of rows. Elsewhere (the SQLite suite, a standalone
 * install on another driver) it is the query builder's own upsert or insert, split to stay under the
 * driver's bound-parameter ceiling.
 *
 * Within a batch, a key that appears twice keeps its last row — what writing the rows one after another would
 * have left — on every driver alike. Postgres would otherwise refuse the batch outright: one statement cannot
 * update the same row twice.
 *
 * For a source whose file is the whole of a table — where a row missing from the file must leave the table —
 * see {@see SnapshotSync} instead: an upsert only ever adds and updates.
 */
final readonly class BulkUpsert
{
    /** SQLite's ceiling on bound parameters in one statement (`SQLITE_MAX_VARIABLE_NUMBER`, 32766 since 3.32). */
    private const SQLITE_MAX_BINDINGS = 32766;

    public function __construct(private DatabaseManager $db)
    {
    }

    /**
     * @param  string  $table  the target table
     * @param  list<array<string, scalar|null>>  $rows  every row with the same columns
     * @param  non-empty-list<non-empty-string>  $uniqueBy  the columns of the unique key the conflict is decided on
     * @param  list<string>  $update  the columns an existing row takes from the incoming one; none keeps it as it is
     * @return int the rows written: the batch, less any key it repeated
     */
    public function write(string $table, array $rows, array $uniqueBy, array $update): int
    {
        if ($rows === []) {
            return 0;
        }

        $rows = self::lastPerKey($rows, $uniqueBy);
        $connection = $this->db->connection();

        if ($connection->getDriverName() === 'pgsql') {
            $grammar = $connection->getQueryGrammar();
            $assignments = implode(', ', array_map(
                static fn (string $column): string => sprintf('%1$s = excluded.%1$s', $grammar->wrap($column)),
                $update,
            ));

            $this->copyInto($connection, $table, $rows, sprintf(
                ' on conflict (%s) do %s',
                implode(', ', array_map($grammar->wrap(...), $uniqueBy)),
                $update === [] ? 'nothing' : "update set {$assignments}",
            ));
        } else {
            foreach (self::statements($rows) as $chunk) {
                $update === []
                    ? $connection->table($table)->insertOrIgnore($chunk)
                    : $connection->table($table)->upsert($chunk, $uniqueBy, $update);
            }
        }

        return count($rows);
    }

    /**
     * Insert a batch of rows that have no key of their own to conflict on — every row is a new one.
     *
     * @param  list<array<string, scalar|null>>  $rows  every row with the same columns
     * @return int the rows written
     */
    public function append(string $table, array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        $connection = $this->db->connection();

        if ($connection->getDriverName() === 'pgsql') {
            $this->copyInto($connection, $table, $rows, '');
        } else {
            foreach (self::statements($rows) as $chunk) {
                $connection->table($table)->insert($chunk);
            }
        }

        return count($rows);
    }

    /**
     * @param  non-empty-list<array<string, scalar|null>>  $rows
     * @return list<list<array<string, scalar|null>>>  the rows split to stay under SQLite's bound-parameter ceiling
     */
    private static function statements(array $rows): array
    {
        return array_chunk($rows, max(1, intdiv(self::SQLITE_MAX_BINDINGS, count($rows[0]))));
    }

    /**
     * @param  non-empty-list<array<string, scalar|null>>  $rows
     * @param  string  $conflict  what the insert does on a key it already holds; empty for none
     */
    private function copyInto(Connection $connection, string $table, array $rows, string $conflict): void
    {
        $grammar = $connection->getQueryGrammar();

        $connection->transaction(static function () use ($connection, $grammar, $table, $rows, $conflict): void {
            // Made inside the transaction, so a failure's rollback takes the staging table with it — a drop
            // in a `finally` would run in the aborted transaction, fail, and hide the error that aborted it.
            $staging = StagingTable::create($connection, $table, array_keys($rows[0]));
            $staging->copy($rows);

            $connection->statement(sprintf(
                'insert into %s (%s) select %2$s from %s%s',
                $grammar->wrapTable($table),
                $staging->columnList(),
                $staging->sql(),
                $conflict,
            ));

            $staging->drop();
        });
    }

    /**
     * @param  non-empty-list<array<string, scalar|null>>  $rows
     * @param  list<string>  $uniqueBy
     * @return non-empty-list<array<string, scalar|null>>
     */
    private static function lastPerKey(array $rows, array $uniqueBy): array
    {
        $byKey = [];

        foreach ($rows as $row) {
            $key = implode("\0", array_map(static fn (string $column): string => (string) $row[$column], $uniqueBy));
            unset($byKey[$key]);
            $byKey[$key] = $row;
        }

        return array_values($byKey);
    }
}
