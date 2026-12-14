<?php

declare(strict_types=1);

namespace Kern\Companies\Ingestion;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;

/**
 * Makes a table equal to a published file that is the whole of it — every row of the table is a row of the
 * file, and a row the file no longer has must leave the table. ONRC's authorised-activity file is one: an
 * activity a company gave up is simply absent from the next edition. An upsert ({@see BulkUpsert}) would keep
 * it for ever.
 *
 * Only the key is staged: the file is copied into a {@see StagingTable} of the key columns, then, in one
 * transaction, the table loses the rows the file lacks and gains the keys it lacks — and nothing else is
 * written. Between two editions of a register almost every row is unchanged, so a re-import writes the
 * difference, not tens of millions of rows and every index over them. The other columns of a new row are
 * filled in SQL, for the new rows alone: a generated id, and constants (the source, the timestamps). Readers
 * see the old table or the new one, never a half-applied file. It needs no right the application lacks: no
 * table is created, renamed or dropped but its own temporary one.
 *
 * It suits a table whose rows are their key — a set, like "this company is authorised for this activity".
 * A row already present is left exactly as it is; a key the file repeats is kept once.
 *
 * Two guards against a broken file, since applying one would delete good data: a file with no rows is
 * refused, and so is one that would remove more than `$maxRemovedPercent` of the table. Either way nothing
 * changes and the run fails with {@see SnapshotRefused}.
 */
final readonly class SnapshotSync
{
    public function __construct(private DatabaseManager $db)
    {
    }

    /**
     * @param  string  $table  the target table
     * @param  list<string>  $key  the table's unique key — not-null columns; each staged row carries exactly these
     * @param  iterable<list<array<string, scalar>>>  $batches  the file's rows, a batch at a time
     * @param  array<string, scalar>  $constants  the other columns of a new row, the same for every one
     */
    public function sync(string $table, array $key, iterable $batches, array $constants, int $maxRemovedPercent): SnapshotChanges
    {
        $connection = $this->db->connection();
        $staging = StagingTable::create($connection, $table, $key);

        try {
            $inFile = 0;

            foreach ($batches as $batch) {
                $staging->copy($batch);
                $inFile += count($batch);
            }

            if ($inFile === 0) {
                throw new SnapshotRefused("The file for {$table} has no rows; the table was left as it is.");
            }

            $staging->analyze();

            return $connection->transaction(
                fn (): SnapshotChanges => $this->apply($connection, $table, $staging, $key, $constants, $inFile, $maxRemovedPercent),
            );
        } finally {
            $staging->drop();
        }
    }

    /**
     * @param  list<string>  $key
     * @param  array<string, scalar>  $constants
     */
    private function apply(
        Connection $connection,
        string $table,
        StagingTable $staging,
        array $key,
        array $constants,
        int $inFile,
        int $maxRemovedPercent,
    ): SnapshotChanges {
        $grammar = $connection->getQueryGrammar();
        $target = $grammar->wrapTable($table);
        $stage = $staging->sql();

        // The same row in both: every key column equal. Not-null columns, so `=` is the whole comparison
        // and the planner is free to hash-join the two.
        $match = implode(' and ', array_map(
            static fn (string $column): string => sprintf('%1$s.%3$s = %2$s.%3$s', $target, $stage, $grammar->wrap($column)),
            $key,
        ));

        $before = $connection->table($table)->count();

        $removed = $connection->affectingStatement(
            "delete from {$target} where not exists (select 1 from {$stage} where {$match})",
        );

        if ($before > 0 && $removed * 100 > $maxRemovedPercent * $before) {
            throw new SnapshotRefused(sprintf(
                'The file would remove %d of the %d rows of %s, more than the %d%% allowed; nothing was changed.',
                $removed,
                $before,
                $table,
                $maxRemovedPercent,
            ));
        }

        // What the table already holds leaves the stage first, so the insert below reads the stage alone. Asked
        // inside the insert, "not in the table yet?" is planned against a table that grows with the insert's own
        // rows: one analysed while empty is planned as a scan per staged row — of a table four million rows long
        // by the end. Asked here, before anything is written, the same plan costs nothing.
        $connection->statement("delete from {$stage} where exists (select 1 from {$target} where {$match})");

        // The new keys, each once, completed with the constants as quoted literals the column type takes in, and
        // in key order: deduplicated by hashing, they would reach the table shuffled, every row a write to a
        // random page of an index larger than memory. Sorted, the key index grows at its end — the first load of
        // the twenty million authorised activities went in about three times faster.
        $pdo = $connection->getPdo();
        $keyList = $staging->columnList();
        $columns = implode(', ', [
            $keyList,
            ...array_map($grammar->wrap(...), array_keys($constants)),
        ]);
        $values = implode(', ', [
            $keyList,
            ...array_map(static fn (bool|float|int|string $value): string => (string) $pdo->quote((string) $value), array_values($constants)),
        ]);

        $added = $connection->affectingStatement(
            "insert into {$target} ({$columns}) select {$values} from (select distinct {$keyList} from {$stage}) as {$grammar->wrap('fresh')} order by {$keyList}",
        );

        return new SnapshotChanges($inFile, $added, $removed);
    }
}
