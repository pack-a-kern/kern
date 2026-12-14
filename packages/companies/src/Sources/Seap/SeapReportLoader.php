<?php

declare(strict_types=1);

namespace Kern\Companies\Sources\Seap;

use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use Kern\Companies\Config\BulkSourceConfig;
use Kern\Companies\Config\DataGovConfig;
use Kern\Companies\Enums\SeapTermKind as Term;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Ingestion\BulkUpsert;
use Kern\Companies\Ingestion\StagingTable;
use Kern\Companies\Models\SeapContractChange;
use Kern\Companies\Models\SeapDirectAcquisition;
use Kern\Companies\Models\SeapProcedure;
use Kern\Companies\Models\SeapProcedureLot;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Reference\TabularReader;
use Kern\Companies\Sources\DataGov\FetchedResource;
use RuntimeException;

/**
 * Streams one SEAP report into the record, a batch of rows at a time (ADR 0032): each row is mapped to the
 * fact it states, the batch's parties, terms and CPV codes are written once through {@see SeapReferences},
 * and the facts are written in one statement per table — never a statement per row.
 *
 * The columns are ADR's own Romanian headers, lower-cased by the reader. A report is read as the kind its header
 * shows ({@see kindOf()}); one whose header is no kind's is refused by name before anything is written. A row
 * with nothing to identify it (no notice, no number, no authority) is not a fact and is passed over.
 */
final readonly class SeapReportLoader
{
    /** A long text — a title, a description of changes — is kept whole up to this, which no report reaches. */
    private const LONG_TEXT = 10000;

    private const CODE_WIDTH = 16;

    private const CONTRACT_NO_WIDTH = 64;

    /**
     * The older contract changes' title over their values — with its section number (2022, early 2024) or without
     * (2023): before, then currency, after and currency as `… (2)`, `… (3)`, `… (4)`.
     */
    private const OLDER_PRICE = ['vii.2.3 creșterea prețului', 'creșterea prețului'];

    private const PROCEDURE_UPDATES = [
        'authority_id', 'title', 'cpv_code', 'notice_type_id', 'procedure_type_id', 'status_id', 'contract_type_id',
        'award_mode_id', 'sent_to_joue', 'has_lots', 'estimated_value_bani', 'currency_id', 'published_at',
        'source_run_id', 'updated_at',
    ];

    /** A procedure row's lot, split off into `ext_seap_procedure_lots`: the report gives a row per lot. */
    private const LOT_COLUMNS = ['lot_no', 'lot_title', 'lot_value_bani'];

    private const LOT_UPDATES = ['title', 'estimated_value_bani', 'source_run_id', 'updated_at'];

    /** The columns a re-read acquisition takes from the newer report; the key and creation stay. */
    private const ACQUISITION_UPDATES = [
        'authority_id', 'supplier_id', 'title', 'cpv_code', 'contract_type_id', 'eu_funded', 'programme_id',
        'value_bani', 'published_at', 'finalized_at', 'source_run_id', 'updated_at',
    ];

    public function __construct(
        private DatabaseManager $db,
        private BulkUpsert $writer,
        private DataGovConfig $dataGov,
        private BulkSourceConfig $procurement,
        private SeapContractAssembly $contracts,
    ) {
    }

    /**
     * The kind of report the file is, by its header ({@see SeapReportKind::confirmedBy()}): the one its title
     * promised, or the one its columns are. Refused by name when the header is no kind's. A file with no rows keeps
     * the promised kind — nothing in it is written.
     */
    public function kindOf(FetchedResource $fetched, SeapReportKind $promised): SeapReportKind
    {
        foreach (TabularReader::rows($fetched->localPath, $fetched->ref->format, $this->procurement->delimiter) as $cells) {
            return $promised->confirmedBy(array_keys($cells)) ?? throw new RuntimeException(
                "{$fetched->ref->fileName} has no '{$promised->columns()[0]}' column, nor any other report's own, so it is not a report the record reads.",
            );
        }

        return $promised;
    }

    /**
     * A report of contract changes has no key to update rows by, so it is read whole in one transaction that
     * first forgets what the file's earlier runs wrote: a file read again replaces its rows, and a failed read
     * leaves none behind.
     *
     * @return int the report's rows written as facts
     */
    public function load(FetchedResource $fetched, SeapReportKind $kind, SourceRun $run, SeapReferences $references): int
    {
        if ($kind !== SeapReportKind::ContractChanges) {
            return $this->stream($fetched, $kind, $run, $references);
        }

        return $this->db->connection()->transaction(function () use ($fetched, $kind, $run, $references): int {
            SeapContractChange::query()
                ->whereIn('source_run_id', SourceRun::query()
                    ->select('id')
                    ->where('source', SourceName::SeapOpenData->value)
                    ->where('resource_id', $fetched->ref->resourceId))
                ->delete();

            return $this->stream($fetched, $kind, $run, $references);
        });
    }

    /**
     * A contracts report's lines are staged whole and put back together as contracts once all are read
     * ({@see SeapContractAssembly}); every other report is written a batch at a time as it is read.
     */
    private function stream(FetchedResource $fetched, SeapReportKind $kind, SourceRun $run, SeapReferences $references): int
    {
        $now = Carbon::now()->toDateTimeString();
        $stamp = ['source_run_id' => $run->id, 'created_at' => $now, 'updated_at' => $now];
        $staging = $kind->isContracts() ? StagingTable::typed($this->db->connection(), SeapContractAssembly::LINE_TYPES) : null;
        $batch = [];
        $written = 0;

        try {
            foreach (TabularReader::rows($fetched->localPath, $fetched->ref->format, $this->procurement->delimiter) as $cells) {
                $fact = $this->map($kind, new SeapRow($cells), $references, $stamp);

                if ($fact === null) {
                    continue;
                }

                $batch[] = $fact;

                if (count($batch) >= ($this->procurement->writeChunk ?? $this->dataGov->writeChunk)) {
                    $written += $this->write($kind, $batch, $references, $staging, $written);
                    $batch = [];
                }
            }

            $written += $this->write($kind, $batch, $references, $staging, $written);

            if ($staging !== null) {
                $this->contracts->assemble($staging, $run, $fetched->ref->resourceId, $now);
            }

            return $written;
        } finally {
            $staging?->drop();
        }
    }

    /**
     * @param  array<string, string>  $stamp  the run and the time every fact of the report is written with
     * @return array{0: array<string, scalar|SeapRef|null>, 1: SeapRef|null}|null  the fact, and for a contract its winner
     */
    private function map(SeapReportKind $kind, SeapRow $row, SeapReferences $refs, array $stamp): ?array
    {
        $authority = $refs->party($row->text(self::CODE_WIDTH, 'cui autoritate contractanta'), $row->text(self::LONG_TEXT, 'autoritate contractanta', 'denumire autoritate contractanta'));

        if ($authority === null) {
            return null;
        }

        $fact = match ($kind) {
            SeapReportKind::Procedures => $this->procedure($row, $refs, $authority),
            SeapReportKind::Contracts, SeapReportKind::AwardsWithoutCall => $this->contract($row, $refs, $authority),
            SeapReportKind::ContractChanges => $this->change($row, $refs, $authority),
            SeapReportKind::DirectAcquisitions, SeapReportKind::DirectAwardNotices => $this->acquisition($row, $refs, $authority),
        };

        if ($fact === null) {
            return null;
        }

        $winner = $kind->isContracts()
            ? $refs->party($row->text(self::CODE_WIDTH * 2, 'cui ofertant castigator'), $row->text(self::LONG_TEXT, 'ofertant castigator'))
            : null;

        return [$fact + $stamp, $winner];
    }

    /** @return array<string, scalar|SeapRef|null>|null */
    private function procedure(SeapRow $row, SeapReferences $refs, SeapRef $authority): ?array
    {
        $notice = $row->text(self::CODE_WIDTH, 'numar anunt initiere');

        return $notice === null ? null : [
            'notice_no' => $notice,
            'authority_id' => $authority,
            'title' => $row->text(self::LONG_TEXT, 'denumire procedura'),
            'cpv_code' => $refs->cpv($row->text(self::CODE_WIDTH, 'cod cpv'), $row->text(self::LONG_TEXT, 'denumire cpv')),
            'notice_type_id' => $refs->term(Term::NoticeType, $row->text(self::LONG_TEXT, 'tip anunt')),
            'procedure_type_id' => $refs->term(Term::ProcedureType, $row->text(self::LONG_TEXT, 'tip procedura')),
            'status_id' => $refs->term(Term::ProcedureStatus, $row->text(self::LONG_TEXT, 'stare procedura')),
            'contract_type_id' => $refs->term(Term::ContractType, $row->text(self::LONG_TEXT, 'tip contract')),
            'award_mode_id' => $refs->term(Term::AwardMode, $row->text(self::LONG_TEXT, 'modalitate de atribuire')),
            'sent_to_joue' => $row->flag('anunt cu transmitere la joue?'),
            'has_lots' => $row->flag('contractul este impartit in loturi?', 'contractul este impartit pe loturi?'),
            'estimated_value_bani' => $row->bani('valoare estimata procedura (ron)', 'valoare estimata procedura'),
            'currency_id' => $refs->term(Term::Currency, $row->text(self::LONG_TEXT, 'moneda')),
            'published_at' => $row->date('data publicare'),
            'lot_no' => $row->text(self::CODE_WIDTH, 'numar lot'),
            'lot_title' => $row->text(self::LONG_TEXT, 'denumire lot'),
            'lot_value_bani' => $row->bani('valoare estimata lot'),
        ];
    }

    /**
     * A contract from the contracts report or from the awards made without a call; the latter carries its own
     * title and names no procedure. The report repeats `data publicare` — the procedure's, then the award
     * notice's — and the reader keeps the later column, the award's.
     *
     * @return array<string, scalar|SeapRef|null>|null
     */
    private function contract(SeapRow $row, SeapReferences $refs, SeapRef $authority): ?array
    {
        $notice = $row->text(self::CODE_WIDTH, 'numar anunt atribuire');

        return $notice === null ? null : [
            'award_notice_no' => $notice,
            'lot_no' => $row->text(self::CODE_WIDTH, 'numar lot') ?? '',
            'contract_no' => $row->text(self::CONTRACT_NO_WIDTH, 'numar contract') ?? '',
            'procedure_notice_no' => $row->text(self::CODE_WIDTH, 'numar anunt initiere'),
            'authority_id' => $authority,
            'title' => $row->text(self::LONG_TEXT, 'denumire contract'),
            'cpv_code' => $refs->cpv($row->text(self::CODE_WIDTH, 'cod cpv'), $row->text(self::LONG_TEXT, 'denumire cpv')),
            'notice_type_id' => $refs->term(Term::NoticeType, $row->text(self::LONG_TEXT, 'tip anunt')),
            'procedure_type_id' => $refs->term(Term::ProcedureType, $row->text(self::LONG_TEXT, 'tip procedura')),
            'legislation_id' => $refs->term(Term::Legislation, $row->text(self::LONG_TEXT, 'tip legislatie')),
            'award_mode_id' => $refs->term(Term::AwardMode, $row->text(self::LONG_TEXT, 'tip incheiere contract')),
            'contract_type_id' => $refs->term(Term::ContractType, $row->text(self::LONG_TEXT, 'tip contract')),
            'award_criteria_id' => $refs->term(Term::AwardCriteria, $row->text(self::LONG_TEXT, 'tip criterii de atribuire', 'criteriu de atribuire')),
            'framework_id' => $refs->term(Term::Framework, $row->text(self::LONG_TEXT, 'incheiat prin')),
            'contract_date' => $row->date('data contract'),
            'published_at' => $row->date('data publicare'),
            'value_bani' => $row->bani('valoare contract (ron)', 'valoare atribuita (ron)'),
        ];
    }

    /** @return list<string> the older values title's column `$suffix` along from it, under each of its names */
    private static function olderPrice(string $suffix): array
    {
        return array_map(static fn (string $title): string => $title . $suffix, self::OLDER_PRICE);
    }

    /** @return array<string, scalar|SeapRef|null>|null */
    private function change(SeapRow $row, SeapReferences $refs, SeapRef $authority): ?array
    {
        // The older forms (2022 to the second quarter of 2024) name their columns otherwise, with their accents, and put
        // the values under one title, "(VII.2.3) Creșterea prețului": before, currency, after, currency.
        $notice = $row->text(self::CODE_WIDTH, 'numar anunt atribuire', 'număr anunț atribuire');
        $description = $row->text(self::LONG_TEXT, 'descrierea modificarilor', 'secunea vii.2.1) descrierea modificarilor');

        return $notice === null || $description === null ? null : [
            'award_notice_no' => $notice,
            'contract_no' => $row->text(self::CONTRACT_NO_WIDTH, 'numar contract') ?? '',
            'authority_id' => $authority,
            'contract_date' => $row->date('data contract'),
            'description' => $description,
            // In the change's own currency (`Moneda`), not lei: these columns carry no "(RON)".
            'value_before_minor' => $row->bani('valoarea totala actualizata a contractului inainte de modificari', ...self::olderPrice('')),
            'value_after_minor' => $row->bani('valoarea totala a contractului dupa modificari', ...self::olderPrice(' (3)')),
            'currency_id' => $refs->term(Term::Currency, $row->text(self::LONG_TEXT, 'moneda', ...self::olderPrice(' (2)'))),
            'published_at' => $row->date('data publicare', 'dată anunț de modificare'),
        ];
    }

    /**
     * A direct purchase (`DA…`) or a direct-award notification (`DAN…`): the two reports differ only in what
     * they call the number, the object and the programme.
     *
     * @return array<string, scalar|SeapRef|null>|null
     */
    private function acquisition(SeapRow $row, SeapReferences $refs, SeapRef $authority): ?array
    {
        $number = $row->text(self::CODE_WIDTH, 'numar achizitie directa', 'numar notificare');

        return $number === null ? null : [
            'number' => $number,
            'authority_id' => $authority,
            'supplier_id' => $refs->party($row->text(self::CODE_WIDTH * 2, 'cui ofertant castigator'), $row->text(self::LONG_TEXT, 'ofertant castigator')),
            'title' => $row->text(self::LONG_TEXT, 'denumire achizitie', 'obiectul achizitiei'),
            'cpv_code' => $refs->cpv($row->text(self::CODE_WIDTH, 'cod cpv'), $row->text(self::LONG_TEXT, 'denumire cpv')),
            'contract_type_id' => $refs->term(Term::ContractType, $row->text(self::LONG_TEXT, 'tip contract')),
            'eu_funded' => $row->flag('finantare prin fonduri comunitare?'),
            'programme_id' => $refs->term(Term::Programme, $row->text(self::LONG_TEXT, 'denumire program', 'tipul de proiect/ program')),
            'value_bani' => $row->bani('valoare achizitie (ron)'),
            'published_at' => $row->date('data publicare'),
            'finalized_at' => $row->date('data finalizare'),
        ];
    }

    /**
     * @param  list<array{0: array<string, scalar|SeapRef|null>, 1: SeapRef|null}>  $batch
     * @param  int  $before  the report's facts already read: where this batch's lines are in the file
     * @return int the facts written
     */
    private function write(SeapReportKind $kind, array $batch, SeapReferences $refs, ?StagingTable $staging, int $before): int
    {
        if ($batch === []) {
            return 0;
        }

        $refs->flush();
        $rows = array_map(static fn (array $fact): array => $refs->resolve($fact[0]), $batch);

        match ($kind) {
            SeapReportKind::Procedures => $this->writeProcedures($rows),
            SeapReportKind::Contracts, SeapReportKind::AwardsWithoutCall => $staging?->copy(self::lines($batch, $rows, $refs, $before)),
            SeapReportKind::ContractChanges => $this->writer->append((new SeapContractChange())->getTable(), $rows),
            SeapReportKind::DirectAcquisitions, SeapReportKind::DirectAwardNotices => $this->writer->write((new SeapDirectAcquisition())->getTable(), $rows, ['number'], self::ACQUISITION_UPDATES),
        };

        return count($rows);
    }

    /**
     * The procedures, then their lots: a procedure divided into lots is a row per lot in the report, written as
     * one procedure with a lot row each.
     *
     * @param  non-empty-list<array<string, scalar|null>>  $rows  the batch's procedures, resolved, each with its lot
     */
    private function writeProcedures(array $rows): void
    {
        $lotColumns = array_flip(self::LOT_COLUMNS);
        $this->writer->write((new SeapProcedure())->getTable(), array_map(static fn (array $row): array => array_diff_key($row, $lotColumns), $rows), ['notice_no'], self::PROCEDURE_UPDATES);

        $ids = [];

        foreach (SeapProcedure::query()->whereIn('notice_no', array_unique(array_column($rows, 'notice_no')))->get(['id', 'notice_no']) as $procedure) {
            $ids[$procedure->notice_no] = $procedure->id;
        }

        $lots = [];

        foreach ($rows as $row) {
            if ($row['lot_no'] !== null) {
                $lots[] = [
                    'procedure_id' => $ids[(string) $row['notice_no']],
                    'lot_no' => $row['lot_no'],
                    'title' => $row['lot_title'],
                    'estimated_value_bani' => $row['lot_value_bani'],
                    'source_run_id' => $row['source_run_id'],
                    'created_at' => $row['created_at'],
                    'updated_at' => $row['updated_at'],
                ];
            }
        }

        $this->writer->write((new SeapProcedureLot())->getTable(), $lots, ['procedure_id', 'lot_no'], self::LOT_UPDATES);
    }

    /**
     * A batch of contract lines as they are staged: each contract's columns, its lot, its one winner and its
     * place in the file — what {@see SeapContractAssembly} puts back together.
     *
     * @param  list<array{0: array<string, scalar|SeapRef|null>, 1: SeapRef|null}>  $batch
     * @param  list<array<string, scalar|null>>  $rows  the batch's lines, resolved
     * @return list<array<string, scalar|null>>
     */
    private static function lines(array $batch, array $rows, SeapReferences $refs, int $before): array
    {
        $lines = [];

        foreach ($rows as $i => $row) {
            $winner = $batch[$i][1];
            $line = [];

            foreach (array_keys(SeapContractAssembly::LINE_TYPES) as $column) {
                $line[$column] = match ($column) {
                    'winner_id' => $winner === null ? null : $refs->id($winner),
                    StagingTable::LINE => $before + $i,
                    default => $row[$column],
                };
            }

            $lines[] = $line;
        }

        return $lines;
    }
}
