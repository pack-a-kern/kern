<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Seap;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Ingestion\BulkUpsert;
use Kern\Companies\Ingestion\StagingTable;
use Kern\Companies\Models\SeapContract;
use Kern\Companies\Models\SeapContractLot;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Support\Value;

/**
 * A contracts report's lines, put back together as the contracts they are (ADR 0032). The report gives a line
 * per lot and winner, and a contract signed for several lots repeats its whole value on each of its lines —
 * Romsilva's contract 1663 (CAN1173907) is 256 150 lei on lots 27, 28 and 29 alike.
 *
 * - A **lot** is the lines of one notice, number, date and lot number; its winners are theirs together (a
 *   contract won jointly is a line per winner).
 * - A **contract** is the lots of one notice, number, date and set of winners: an authority reuses a number
 *   within a notice, the same day, for contracts signed with different suppliers.
 * - Its **value** is counted once — the one its lots repeat — or, when each lot has its own, their sum; a lot
 *   keeps a value only then.
 *
 * The lines of one contract can be anywhere in the file, so the whole report is staged first and read back a
 * slice of award notices at a time, in file order. A notice the file names is rewritten whole: a contract the
 * same file read earlier no longer lists is removed, with its lots and winners.
 */
final readonly class SeapContractAssembly
{
    /** The staged lines, typed: a contract's columns, its lot, its one winner, and its place in the file. */
    public const LINE_TYPES = [
        'award_notice_no' => 'text', 'lot_no' => 'text', 'contract_no' => 'text', 'procedure_notice_no' => 'text',
        'authority_id' => 'bigint', 'title' => 'text', 'cpv_code' => 'text', 'notice_type_id' => 'bigint',
        'procedure_type_id' => 'bigint', 'legislation_id' => 'bigint', 'award_mode_id' => 'bigint',
        'contract_type_id' => 'bigint', 'award_criteria_id' => 'bigint', 'framework_id' => 'bigint',
        'contract_date' => 'date', 'published_at' => 'date', 'value_bani' => 'bigint', 'winner_id' => 'bigint',
        StagingTable::LINE => 'bigint',
    ];

    /** The columns a contract takes from its first line. */
    private const CONTRACT_COLUMNS = [
        'award_notice_no', 'contract_no', 'procedure_notice_no', 'authority_id', 'title', 'cpv_code', 'notice_type_id',
        'procedure_type_id', 'legislation_id', 'award_mode_id', 'contract_type_id', 'award_criteria_id',
        'framework_id', 'contract_date', 'published_at',
    ];

    /** What a contract read again takes from the newer report; its key and creation stay. */
    private const UPDATES = [
        'procedure_notice_no', 'authority_id', 'title', 'cpv_code', 'notice_type_id', 'procedure_type_id',
        'legislation_id', 'award_mode_id', 'contract_type_id', 'award_criteria_id', 'framework_id', 'published_at',
        'value_bani', 'source_run_id', 'updated_at',
    ];

    /**
     * Lines read back at a time, give or take one notice: the slice is whole notices up to this many lines. Counted
     * in lines rather than notices because a notice's size varies by three orders of magnitude — a framework for
     * medicines is hundreds of lots, each with several winners — and a slice of a thousand such notices ran a
     * worker out of memory.
     */
    private const LINES_PER_SLICE = 5000;

    /** Ids per `in (…)` list, under either driver's ceiling on bound parameters. */
    private const IDS_PER_STATEMENT = 1000;

    public function __construct(private DatabaseManager $db, private BulkUpsert $writer)
    {
    }

    /**
     * @param  string  $resourceId  the file's own id: the contracts its earlier reads wrote are the ones it may remove
     */
    public function assemble(StagingTable $staging, SourceRun $run, string $resourceId, string $now): void
    {
        $connection = $this->db->connection();
        $staging->index('award_notice_no', StagingTable::LINE);
        $staging->analyze();
        $after = '';

        while (true) {
            $notices = $this->slice($connection, $staging, $after);

            if ($notices === []) {
                return;
            }

            $after = $notices[array_key_last($notices)];
            // Streamed into the contracts as they are read: the lines are never all held at once beside them.
            $lines = $this->staged($connection, $staging)->whereIn('award_notice_no', $notices)
                ->orderBy('award_notice_no')->orderBy(StagingTable::LINE)->cursor();

            $this->write(self::contracts($lines), $notices, $run, $resourceId, $now);
        }
    }

    /**
     * The next notices after `$after`, whole, up to {@see self::LINES_PER_SLICE} lines between them — and always at
     * least one, however many lines it has, so a slice never stops short of progress.
     *
     * @return list<string>
     */
    private function slice(Connection $connection, StagingTable $staging, string $after): array
    {
        $sizes = $this->staged($connection, $staging)->where('award_notice_no', '>', $after)
            ->groupBy('award_notice_no')->orderBy('award_notice_no')->limit(self::LINES_PER_SLICE)
            ->select('award_notice_no')->selectRaw('count(*) as line_count')->get();

        $notices = [];
        $lines = 0;

        foreach ($sizes as $size) {
            /** @var object{award_notice_no: scalar, line_count: scalar} $size */
            $count = Value::int($size->line_count);

            if ($notices !== [] && $lines + $count > self::LINES_PER_SLICE) {
                break;
            }

            $notices[] = Value::text($size->award_notice_no);
            $lines += $count;
        }

        return $notices;
    }

    private function staged(Connection $connection, StagingTable $staging): QueryBuilder
    {
        // As an expression: the temporary table's name is already quoted, and takes no connection prefix.
        return $connection->query()->from(new Expression($staging->sql()));
    }

    /**
     * The lines as contracts, each with its key, its first line, its winners and its lots' values by lot number.
     *
     * @param  iterable<object>  $lines  in file order
     * @return array<string, array{line: array<string, scalar|null>, winners: list<int>, lots: array<string, int|null>}>
     */
    private static function contracts(iterable $lines): array
    {
        $lots = [];

        foreach ($lines as $staged) {
            /** @var array<string, scalar|null> $line */
            $line = (array) $staged;
            $lot = implode("\0", [Value::text($line['award_notice_no']), Value::text($line['contract_no']), Value::text($line['contract_date'] ?? ''), Value::text($line['lot_no'])]);
            $lots[$lot] ??= ['line' => $line, 'winners' => [], 'value' => null];

            if ($line['winner_id'] !== null) {
                $lots[$lot]['winners'][Value::int($line['winner_id'])] = Value::int($line['winner_id']);
            }

            $lots[$lot]['value'] ??= Value::intOrNull($line['value_bani']);
        }

        $contracts = [];

        foreach ($lots as ['line' => $line, 'winners' => $winners, 'value' => $value]) {
            $winners = array_values($winners);
            sort($winners);
            $key = sha1(implode("\0", [Value::text($line['award_notice_no']), Value::text($line['contract_no']), Value::text($line['contract_date'] ?? ''), implode(',', $winners)]));
            $contracts[$key] ??= ['line' => $line, 'winners' => $winners, 'lots' => []];
            $contracts[$key]['lots'][Value::text($line['lot_no'])] = $value;
        }

        return $contracts;
    }

    /**
     * @param  array<string, array{line: array<string, scalar|null>, winners: list<int>, lots: array<string, int|null>}>  $contracts
     * @param  list<string>  $notices
     */
    private function write(array $contracts, array $notices, SourceRun $run, string $resourceId, string $now): void
    {
        $rows = [];

        foreach ($contracts as $key => $contract) {
            $row = ['contract_key' => $key];

            foreach (self::CONTRACT_COLUMNS as $column) {
                $row[$column] = $contract['line'][$column];
            }

            $rows[] = $row + [
                'value_bani' => self::value($contract['lots']),
                'source_run_id' => $run->id,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $table = (new SeapContract())->getTable();
        $this->writer->write($table, $rows, ['contract_key'], self::UPDATES);

        // What this file wrote before under these notices and no longer lists goes, its lots and winners with it.
        SeapContract::query()->whereIn('award_notice_no', $notices)->where('source_run_id', '<>', $run->id)
            ->whereIn('source_run_id', SourceRun::query()->select('id')->where('source', SourceName::SeapOpenData->value)->where('resource_id', $resourceId))
            ->delete();

        /** @var array<string, int> $ids */
        $ids = SeapContract::query()->whereIn('award_notice_no', $notices)->where('source_run_id', $run->id)->pluck('id', 'contract_key')->all();
        $winners = [];
        $lots = [];

        foreach ($contracts as $key => $contract) {
            foreach ($contract['winners'] as $party) {
                $winners[] = ['contract_id' => $ids[$key], 'party_id' => $party];
            }

            $own = count(array_unique(array_filter($contract['lots'], static fn (?int $value): bool => $value !== null))) > 1;

            foreach ($contract['lots'] as $lotNo => $value) {
                if ($lotNo !== '') {
                    $lots[] = ['contract_id' => $ids[$key], 'lot_no' => (string) $lotNo, 'value_bani' => $own ? $value : null];
                }
            }
        }

        // Lots and winners are the contract's, rewritten with it; a lot's procedure lot is linked after the import.
        foreach (array_chunk(array_values($ids), self::IDS_PER_STATEMENT) as $chunk) {
            SeapContractLot::query()->whereIn('contract_id', $chunk)->delete();
            $this->db->connection()->table(SeapContract::WINNERS_TABLE)->whereIn('contract_id', $chunk)->delete();
        }

        $this->writer->append((new SeapContractLot())->getTable(), $lots);
        $this->writer->append(SeapContract::WINNERS_TABLE, $winners);
    }

    /**
     * A contract's value: the one its lots repeat, else their sum — null when no lot has one.
     *
     * @param  array<string, int|null>  $lots
     */
    private static function value(array $lots): ?int
    {
        $values = array_filter($lots, static fn (?int $value): bool => $value !== null);

        return match (true) {
            $values === [] => null,
            count(array_unique($values)) === 1 => reset($values),
            default => array_sum($values),
        };
    }
}
