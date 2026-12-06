<?php

declare(strict_types=1);

namespace Kern\Companies\Ingestion;

use Illuminate\Database\Connection;
use Pdo\Pgsql;
use RuntimeException;

/**
 * A temporary table shaped like some columns of a target table, for rows on their way into it: the batch a
 * {@see BulkUpsert} merges, the whole file a {@see SnapshotSync} compares the table against, or ({@see typed()})
 * a report's lines before they are reassembled.
 *
 * Temporary, so it is private to this connection — no other session sees it — and Postgres drops it itself
 * if the connection ends (a worker killed mid-import leaves nothing behind). It is still dropped explicitly
 * by its owner: a queue worker keeps one connection across many jobs, so "when the session ends" can be days.
 * It needs no right the application does not already have: any role may create temporary tables, while the
 * runtime role owns no table and may create none in the schema.
 *
 * Rows go in with `COPY` on Postgres — no bound parameters, no per-row statement — and through the query
 * builder elsewhere, in statements sized under SQLite's bound-parameter ceiling.
 */
final readonly class StagingTable
{
    /** SQLite's ceiling on bound parameters in one statement (`SQLITE_MAX_VARIABLE_NUMBER`, 32766 since 3.32). */
    private const SQLITE_MAX_BINDINGS = 32766;

    /**
     * @param  list<string>  $columns
     */
    private function __construct(
        private Connection $connection,
        public string $name,
        public array $columns,
    ) {
    }

    /** The column a numbered staging table adds: each row's place in the file, so the last of a repeated key can win. */
    public const LINE = 'line';

    /**
     * A new, empty staging table with these columns of `$target`, typed as the target types them — no key,
     * no index, no constraint, so filling it is a plain append. A `$numbered` one also has {@see LINE}, an
     * integer the caller fills with each row's place in the file.
     *
     * @param  list<string>  $columns
     */
    public static function create(Connection $connection, string $target, array $columns, bool $numbered = false): self
    {
        $staging = new self($connection, 'companies_staging_' . bin2hex(random_bytes(6)), $numbered ? [...$columns, self::LINE] : $columns);
        $grammar = $connection->getQueryGrammar();
        $select = implode(', ', array_map($grammar->wrap(...), $columns)) . ($numbered ? ', 0 as ' . $grammar->wrap(self::LINE) : '');

        $connection->statement(sprintf(
            'create temporary table %s as select %s from %s where 1 = 0',
            $staging->sql(),
            $select,
            $grammar->wrapTable($target),
        ));

        return $staging;
    }

    /**
     * A new, empty staging table whose rows are not one table's: each column typed as given (`text`, `bigint`,
     * `date` — the types both drivers spell alike). For rows that are reassembled before they are written, as a
     * report's contract lines are into contracts, their lots and their winners.
     *
     * @param  non-empty-array<string, 'text'|'bigint'|'date'>  $types
     */
    public static function typed(Connection $connection, array $types): self
    {
        $staging = new self($connection, 'companies_staging_' . bin2hex(random_bytes(6)), array_keys($types));
        $grammar = $connection->getQueryGrammar();
        $columns = [];

        foreach ($types as $column => $type) {
            $columns[] = "{$grammar->wrap($column)} {$type}";
        }

        $connection->statement(sprintf('create temporary table %s (%s)', $staging->sql(), implode(', ', $columns)));

        return $staging;
    }

    /** An index over these columns, once the rows are in: the order the rows are read back in, off the index. */
    public function index(string ...$columns): void
    {
        $grammar = $this->connection->getQueryGrammar();

        $this->connection->statement(sprintf(
            'create index %s on %s (%s)',
            $grammar->wrap($this->name . '_read'),
            $this->sql(),
            implode(', ', array_map($grammar->wrap(...), $columns)),
        ));
    }

    /**
     * @param  list<array<string, scalar|null>>  $rows  each with exactly this table's columns, in its order
     */
    public function copy(array $rows): void
    {
        if ($rows === []) {
            return;
        }

        if ($this->connection->getDriverName() !== 'pgsql') {
            $perStatement = max(1, intdiv(self::SQLITE_MAX_BINDINGS, count($this->columns)));

            foreach (array_chunk($rows, $perStatement) as $chunk) {
                $this->connection->table($this->name)->insert($chunk);
            }

            return;
        }

        $pdo = $this->connection->getPdo();

        if (! $pdo instanceof Pgsql) {
            throw new RuntimeException('A Postgres connection without Pdo\Pgsql cannot COPY.');
        }

        $lines = array_map(static fn (array $row): string => self::copyLine($row), $rows);

        // The null marker is written doubled: PDO quotes it as an E'…' string, which halves the backslash,
        // so the server receives the `\N` each line carries for a null.
        if (! $pdo->copyFromArray($this->name, $lines, "\t", '\\\\N', implode(',', $this->columns))) {
            throw new RuntimeException("COPY into staging table {$this->name} failed.");
        }
    }

    /**
     * Fresh statistics, so the planner sizes the comparison that follows from the rows actually staged: a
     * temporary table is never analysed by autovacuum, and without them a join against millions of staged
     * rows can be planned as though there were none.
     */
    public function analyze(): void
    {
        if ($this->connection->getDriverName() === 'pgsql') {
            $this->connection->statement('analyze ' . $this->sql());
        }
    }

    public function drop(): void
    {
        $this->connection->statement('drop table if exists ' . $this->sql());
    }

    /**
     * The table's name, quoted for SQL. `wrap`, not `wrapTable`: a temporary table takes no connection prefix.
     * Built from random hex alone — no input reaches it — so it is safe in raw SQL.
     *
     * @return literal-string
     */
    public function sql(): string
    {
        /** @var literal-string $sql */
        $sql = $this->connection->getQueryGrammar()->wrap($this->name);

        return $sql;
    }

    public function columnList(): string
    {
        return implode(', ', array_map($this->connection->getQueryGrammar()->wrap(...), $this->columns));
    }

    /**
     * One row in `COPY`'s text format: tab-separated, `\N` for a null, and the four characters that would
     * otherwise end a field or a line escaped.
     *
     * @param  array<string, scalar|null>  $row
     */
    private static function copyLine(array $row): string
    {
        return implode("\t", array_map(static function (bool|float|int|string|null $value): string {
            if ($value === null) {
                return '\\N';
            }

            if (is_bool($value)) {
                return $value ? 't' : 'f';
            }

            return strtr((string) $value, ['\\' => '\\\\', "\t" => '\\t', "\n" => '\\n', "\r" => '\\r']);
        }, array_values($row)));
    }
}
