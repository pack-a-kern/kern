<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Onrc;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Ingestion\CompanyChanges;
use Kern\Companies\Ingestion\SnapshotRefused;
use Kern\Companies\Ingestion\SnapshotSync;
use Kern\Companies\Ingestion\StagingTable;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyFormerRegistration;
use Kern\Companies\Support\Value;

/**
 * Merge ONRC's firm register into the companies, writing only what changed. The whole file is copied into a
 * {@see StagingTable} (no index, a plain append), then, in one transaction, set-based:
 *
 * - **new** companies are inserted, as the file gives them, each with its standing ({@see CompanyStanding::joined()})
 *   — a row written once, never inserted and then rewritten, with every index over it, to set it;
 * - **changed** ones — any identity or address field differs, or another source added it — are rewritten;
 * - ones the file **no longer lists** are marked `missing_since`, and ones it lists **again** cleared.
 *
 * Every other company is compared and left alone. Between two editions almost nothing changes, so a re-import
 * writes thousands of rows, not four million rows and every index over them. A file that would mark more than
 * the allowed share of the companies missing is refused as broken, and nothing changes.
 *
 * A CUI the file lists more than once — a company that moved county is struck out of the old register and entered
 * in the new one, under the same CUI — keeps the registration it lives under: one not struck out, then the most
 * recently entered, then the last listed. Every other registration it held is kept as a former one
 * ({@see CompanyFormerRegistration}), rewritten whole each run. Plain SQL on Postgres and SQLite alike.
 */
final readonly class CompanyMerge
{
    /**
     * The columns the file gives, the fiscal code first: what is compared, and what a change rewrites. Its county
     * and locality arrive as their spelling's id ({@see \Kern\Companies\Reference\PlaceNames::pointAtPlaces()}).
     */
    public const COLUMNS = ['cui', 'reg_com', 'name', 'legal_form', 'place_name_id', 'address', 'postal_code', 'registered_at'];

    public function __construct(private DatabaseManager $db)
    {
    }

    /**
     * @param  iterable<list<array<string, scalar|null>>>  $batches  the file's companies, a batch at a time, each
     *     row with {@see COLUMNS} and {@see StagingTable::LINE}, its place in the file
     */
    public function merge(iterable $batches, string $evidenceKey, string $now, int $maxMissingPercent): CompanyChanges
    {
        $connection = $this->db->connection();
        $staging = StagingTable::create($connection, (new Company())->getTable(), self::COLUMNS, numbered: true);

        try {
            foreach ($batches as $batch) {
                $staging->copy($batch);
            }

            $stage = $staging->sql();
            $inFile = Value::int($connection->scalar("select count(distinct cui) from {$stage}"));

            if ($inFile === 0) {
                throw new SnapshotRefused('The firm register has no company with a fiscal code; the companies were left as they are.');
            }

            $staging->analyze();

            return $connection->transaction(
                fn (): CompanyChanges => $this->apply($connection, $stage, $inFile, $evidenceKey, $now, $maxMissingPercent),
            );
        } finally {
            $staging->drop();
        }
    }

    /**
     * A CUI listed more than once keeps one registration ({@see CompanyMerge}); the others it held become its
     * former ones, each number once, and leave the stage. Only the repeated CUIs are ranked.
     */
    private function keepOneRegistration(Connection $connection, string $stage): void
    {
        $grammar = $connection->getQueryGrammar();
        $line = $grammar->wrap(StagingTable::LINE);
        $former = $grammar->wrapTable((new CompanyFormerRegistration())->getTable());
        // The stage is `f`, the firm register's row.
        $struckOut = CompanyStanding::radiated($connection, 'f.reg_com', 'f.cui');
        $columns = implode(', ', self::COLUMNS);

        $ranked = "with ranked as (select f.{$line} as line, f.cui, f.reg_com, row_number() over (partition by f.cui order by "
            . "case when {$struckOut} then 1 else 0 end, case when f.registered_at is null then 1 else 0 end, "
            . "f.registered_at desc, f.{$line} desc) as place "
            . "from {$stage} f where f.cui in (select cui from {$stage} group by cui having count(*) > 1))";

        $connection->statement("delete from {$former}");
        $connection->statement(
            "{$ranked}, kept as (select cui, reg_com from ranked where place = 1), "
            . 'others as (select r.line, row_number() over (partition by r.cui, r.reg_com order by r.line desc) as once from ranked r '
            . 'where r.place > 1 and not exists (select 1 from kept k where k.cui = r.cui and k.reg_com = r.reg_com)) '
            . "insert into {$former} ({$columns}) select {$columns} from {$stage} where {$line} in (select line from others where once = 1)",
        );
        $connection->statement("{$ranked} delete from {$stage} where {$line} in (select line from ranked where place > 1)");
    }

    private function apply(Connection $connection, string $stage, int $inFile, string $evidenceKey, string $now, int $maxMissingPercent): CompanyChanges
    {
        $this->keepOneRegistration($connection, $stage);

        $grammar = $connection->getQueryGrammar();
        $companies = $grammar->wrapTable((new Company())->getTable());
        $onrc = SourceName::Onrc->value;
        $inStage = "exists (select 1 from {$stage} s where s.cui = {$companies}.cui)";

        $before = Value::int($connection->scalar("select count(*) from {$companies} where source = ?", [$onrc]));
        $missing = $connection->affectingStatement(
            "update {$companies} set missing_since = ?, updated_at = ? where source = ? and missing_since is null and not {$inStage}",
            [$now, $now, $onrc],
        );

        if ($before > 0 && $missing * 100 > $maxMissingPercent * $before) {
            throw new SnapshotRefused(sprintf(
                'The firm register would leave %d of the %d companies unlisted, more than the %d%% allowed; nothing was changed.',
                $missing,
                $before,
                $maxMissingPercent,
            ));
        }

        $returned = $connection->affectingStatement(
            "update {$companies} set missing_since = null, updated_at = ? where missing_since is not null and {$inStage}",
            [$now],
        );

        $data = array_slice(self::COLUMNS, 1);
        $assignments = implode(', ', array_map(static fn (string $column): string => "{$column} = s.{$column}", $data));
        $differs = implode(' or ', array_map(
            fn (string $column): string => $this->differs($connection, "{$companies}.{$column}", "s.{$column}"),
            $data,
        ));

        $changed = $connection->affectingStatement(
            "update {$companies} set {$assignments}, source = ?, raw_object_key = ?, updated_at = ? from {$stage} s "
            . "where s.cui = {$companies}.cui and ({$differs} or {$companies}.source <> ?)",
            [$onrc, $evidenceKey, $now, $onrc],
        );

        $columns = implode(', ', self::COLUMNS);
        $fromStage = implode(', ', array_map(static fn (string $column): string => "s.{$column}", self::COLUMNS));
        [$standingJoins, $standing] = CompanyStanding::joined($connection, 's.reg_com', 's.cui');
        // A value selected into a timestamp column: Postgres types a bare parameter there as text.
        $at = $connection->getDriverName() === 'pgsql' ? '?::timestamptz' : '?';

        // What is held leaves the stage before anything is inserted ({@see SnapshotSync} — the same trap): the
        // insert then reads the stage alone, never a table growing under it.
        $connection->statement("delete from {$stage} where exists (select 1 from {$companies} c where c.cui = {$stage}.cui)");

        $added = $connection->affectingStatement(
            "insert into {$companies} ({$columns}, status, source, raw_object_key, first_seen_at, created_at, updated_at) "
            . "select {$fromStage}, {$standing}, ?, ?, {$at}, {$at}, {$at} from {$stage} s {$standingJoins}",
            [$onrc, $evidenceKey, $now, $now, $now],
        );

        return new CompanyChanges($inFile, $added, $changed, $missing, $returned);
    }

    /** `a` and `b` differ, a null against a value counting as a difference. */
    private function differs(Connection $connection, string $a, string $b): string
    {
        return $connection->getDriverName() === 'pgsql' ? "{$a} is distinct from {$b}" : "{$a} is not {$b}";
    }
}
