<?php

declare(strict_types=1);

namespace Kern\Companies\Queries;

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Kern\Companies\Models\PlaceName;
use Kern\Companies\Models\SeapContract;
use Kern\Companies\Models\SeapContractChange;
use Kern\Companies\Models\SeapContractLot;
use Kern\Companies\Models\SeapCpvCode;
use Kern\Companies\Models\SeapDirectAcquisition;
use Kern\Companies\Models\SeapParty;
use Kern\Companies\Models\SeapProcedure;
use Kern\Companies\Models\SeapProcedureLot;
use Kern\Companies\Models\SeapTerm;
use Kern\Companies\Models\TerritorialUnit;

/**
 * Public procurement as one body (ADR 0032): contracts and direct acquisitions read the same way, whichever a
 * question narrows to ({@see ProcurementFilter}). Both kinds are one UNION ALL — kind, id, day, value, authority,
 * CPV, contract type, supplier — that every answer is read off:
 *
 *  - {@see page()}: the records, newest first, a page at a time;
 *  - {@see summary()}: how many and for how much, by year and by month, and how many authorities and suppliers;
 *  - {@see top()}: the authorities, suppliers, CPV codes or localities with the most, by value.
 *
 * Every filter lands on an indexed column (authority, supplier, CPV, day; a title through its trigram index;
 * a place through the parties' place pointer). A page's records are loaded with their parties and where those
 * are, one query per relation, however long the page.
 */
final readonly class ProcurementRecords
{
    /** What a contract is shown with: its parties and their places, CPV label, and the procedure and lot that may title it. */
    private const CONTRACT_RELATIONS = [
        'authority.place.county', 'authority.place.locality', 'winners.place.county', 'winners.place.locality',
        'cpv', 'procedure:id,title', 'lots:id,contract_id,lot_no', 'lots.procedureLot:id,title',
    ];

    /** What a direct acquisition is shown with. */
    private const ACQUISITION_RELATIONS = [
        'authority.place.county', 'authority.place.locality', 'supplier.place.county', 'supplier.place.locality', 'cpv',
    ];

    /** A contract's SEAP terms: kind => its column. */
    private const CONTRACT_TERMS = [
        'notice_type' => 'notice_type_id', 'procedure_type' => 'procedure_type_id', 'legislation' => 'legislation_id',
        'award_mode' => 'award_mode_id', 'contract_type' => 'contract_type_id', 'award_criteria' => 'award_criteria_id',
        'framework' => 'framework_id',
    ];

    /** A direct acquisition's SEAP terms. */
    private const ACQUISITION_TERMS = ['contract_type' => 'contract_type_id', 'programme' => 'programme_id'];

    /** What {@see top()} can rank by. */
    public const BY_AUTHORITY = 'authorities';

    public const BY_SUPPLIER = 'suppliers';

    public const BY_CPV = 'cpv';

    public const BY_LOCALITY = 'localities';

    /** What the roll-up calls each ranking. */
    private const DIMENSIONS = [self::BY_AUTHORITY => 'authority', self::BY_SUPPLIER => 'supplier', self::BY_CPV => 'cpv', self::BY_LOCALITY => 'locality'];

    public function __construct(private RolledUp $rolledUp)
    {
    }

    /** The records a filter names, newest first (undated last), a page at a time. */
    public function page(ProcurementFilter $filter, int $page, int $perPage): ProcurementPage
    {
        $rows = $this->rows($filter);

        $skip = ($page - 1) * $perPage;
        // Undated last: Postgres puts nulls first in a descending order unless told, SQLite last already. Said this
        // way rather than as a `day is null` sort, so each kind's newest-first index serves it.
        $newest = $this->connection()->getDriverName() === 'pgsql' ? 'day desc nulls last' : 'day desc';
        // Each kind's newest, as many as the page reaches, read down its own index; then those few put in order.
        // In order over both at once, every record would be sorted to find them.
        $union = null;

        foreach ($this->parts($filter) as $part) {
            $part = $this->connection()->query()->fromSub($part, 'p')->select(['kind', 'id', 'day'])
                ->orderByRaw($newest)->orderByDesc('id')->limit($skip + $perPage);
            $union === null ? $union = $part : $union->unionAll($part);
        }

        /** @var list<object{kind: string, id: int|string}> $slice */
        $slice = $this->connection()->query()->fromSub($union ?? $rows, 'n')->select(['kind', 'id'])
            ->orderByRaw($newest)->orderBy('kind')->orderByDesc('id')
            ->offset($skip)->limit($perPage)->get()->all();
        // Counting every record a wide question names is most of its time; the roll-up has the count.
        $total = $this->rolledUp->lines($filter, 'total')?->where('kind', $filter->kind ?? 'all')->value('records');

        return new ProcurementPage(total: is_numeric($total) ? (int) $total : (clone $rows)->count(), records: $this->load($slice));
    }

    /** How much a filter names: count and value, by year and by month, and how many authorities and suppliers. */
    public function summary(ProcurementFilter $filter): ProcurementSummary
    {
        $rolledUp = $this->summaryRolledUp($filter);

        if ($rolledUp !== null) {
            return $rolledUp;
        }

        $rows = $this->rows($filter);
        $pgsql = $this->connection()->getDriverName() === 'pgsql';
        $sum = (clone $rows)->selectRaw('count(*) as n, coalesce(sum(value_bani), 0) as v, count(distinct authority_id) as a')->first();
        $suppliers = $this->rows($filter, perSupplier: true)->whereNotNull('supplier_id')->distinct()->count('supplier_id');
        $months = $this->periods(clone $rows, $pgsql ? "to_char(day, 'YYYY-MM')" : "strftime('%Y-%m', day)");

        return new ProcurementSummary(
            total: (int) ($sum->n ?? 0),
            valueBani: (int) ($sum->v ?? 0),
            authorities: (int) ($sum->a ?? 0),
            suppliers: $suppliers,
            years: self::years($months),
            months: $months,
        );
    }

    /**
     * The authorities, suppliers, CPV codes or localities (where the authority is) a filter names the most of,
     * by value — each with its count and value by kind and by contract type. Four queries whatever the limit:
     * the ranking, the breakdown of the ranked, their names, the contract types' labels.
     *
     * @return list<ProcurementTop>
     */
    public function top(ProcurementFilter $filter, string $by, int $limit): array
    {
        $lines = $this->rolledUp->lines($filter, self::DIMENSIONS[$by] ?? 'authority');

        if ($lines !== null) {
            return $this->topRolledUp($lines, $filter, $by, $limit);
        }

        [$rows, $key] = match ($by) {
            self::BY_SUPPLIER => [$this->rows($filter, perSupplier: true), 'supplier_id'],
            self::BY_CPV => [$this->rows($filter), 'cpv_code'],
            self::BY_LOCALITY => [$this->byLocality($this->rows($filter)), 'locality_code'],
            default => [$this->rows($filter), 'authority_id'],
        };
        $rows->whereNotNull($key);

        $ranked = (clone $rows)->select($key)->selectRaw('count(*) as n, coalesce(sum(value_bani), 0) as v')
            ->groupBy($key)->orderByDesc('v')->orderBy($key)->limit($limit)->get();
        $keys = $ranked->pluck($key)->map(self::text(...))->values()->all();

        if ($keys === []) {
            return [];
        }

        $split = (clone $rows)->select([$key, 'kind', 'contract_type_id'])->selectRaw('count(*) as n, coalesce(sum(value_bani), 0) as v')
            ->whereIn($key, $keys)->groupBy([$key, 'kind', 'contract_type_id'])->get();
        $types = SeapTerm::query()->whereKey($split->pluck('contract_type_id')->filter()->unique()->values()->all())->pluck('label', 'id')->all();
        $named = $this->named($by, array_values($keys));
        $top = [];

        foreach ($ranked as $row) {
            $id = self::text($row->{$key});
            $byKind = [];
            $byType = [];

            foreach ($split->where($key, $row->{$key}) as $part) {
                $kind = self::text($part->kind);
                $type = $types[self::number($part->contract_type_id)] ?? null;
                $byKind[$kind] = self::add($byKind[$kind] ?? null, self::number($part->n), self::number($part->v));

                if (is_string($type)) {
                    $byType[$type] = self::add($byType[$type] ?? null, self::number($part->n), self::number($part->v));
                }
            }

            $top[] = new ProcurementTop(
                key: $id,
                name: $named[$id]['name'] ?? $id,
                party: $named[$id]['party'] ?? null,
                place: $named[$id]['place'] ?? null,
                count: self::number($row->n),
                valueBani: self::number($row->v),
                byKind: $byKind,
                byType: $byType,
            );
        }

        return $top;
    }

    /** {@see summary()} from the roll-up, when it holds the question; null when it does not. */
    private function summaryRolledUp(ProcurementFilter $filter): ?ProcurementSummary
    {
        $total = $this->rolledUp->lines($filter, 'total');
        $months = $this->rolledUp->lines($filter, 'month');

        if ($total === null || $months === null) {
            return null;
        }

        $row = $total->where('kind', $filter->kind ?? 'all')->first(['records', 'value_bani', 'authorities', 'suppliers']);
        $periods = array_values($months->when($filter->kind !== null, static fn (QueryBuilder $in): QueryBuilder => $in->where('kind', $filter->kind))
            ->selectRaw('key as period, sum(records) as n, sum(value_bani) as v')->groupBy('key')->orderBy('key')->get()
            ->map(static fn (object $month): array => [
                'period' => self::text($month->period ?? ''),
                'count' => self::number($month->n ?? 0),
                'value_bani' => self::number($month->v ?? 0),
            ])->all());

        return new ProcurementSummary(
            total: self::number($row->records ?? 0),
            valueBani: self::number($row->value_bani ?? 0),
            authorities: self::number($row->authorities ?? 0),
            suppliers: self::number($row->suppliers ?? 0),
            years: self::years($periods),
            months: $periods,
        );
    }

    /**
     * {@see top()} from the roll-up's lines: the ranking, then the ranked keys' split by kind and contract type —
     * two reads of a few rows, whatever the records.
     *
     * @return list<ProcurementTop>
     */
    private function topRolledUp(QueryBuilder $lines, ProcurementFilter $filter, string $by, int $limit): array
    {
        // Everywhere, the lines of each key are kept summed; in a place, summed here, from its few.
        $ranked = ($filter->placed()
            ? (clone $lines)->whereNotNull('contract_type_id')
                ->when($filter->kind !== null, static fn (QueryBuilder $in): QueryBuilder => $in->where('kind', $filter->kind))
                ->groupBy('key')->select('key')->selectRaw('sum(records) as records, sum(value_bani) as value_bani')
            : (clone $lines)->where('kind', $filter->kind ?? 'all')->whereNull('contract_type_id')->select(['key', 'records', 'value_bani']))
            ->orderByDesc('value_bani')->orderBy('key')->limit($limit)->get();
        /** @var list<string> $keys */
        $keys = array_values($ranked->pluck('key')->map(self::text(...))->all());

        if ($keys === []) {
            return [];
        }

        $split = (clone $lines)->whereIn('key', $keys)->whereNotNull('contract_type_id')
            ->when($filter->kind !== null, static fn (QueryBuilder $in): QueryBuilder => $in->where('kind', $filter->kind))
            ->get(['key', 'kind', 'contract_type_id', 'records', 'value_bani']);
        $types = SeapTerm::query()->whereKey($split->pluck('contract_type_id')->filter()->unique()->values()->all())->pluck('label', 'id')->all();
        $named = $this->named($by, $keys);
        $top = [];

        foreach ($ranked as $row) {
            $id = self::text($row->key);
            $byKind = [];
            $byType = [];

            foreach ($split->where('key', $row->key) as $part) {
                $kind = self::text($part->kind);
                $type = $types[self::number($part->contract_type_id)] ?? null;
                $byKind[$kind] = self::add($byKind[$kind] ?? null, self::number($part->records), self::number($part->value_bani));

                if (is_string($type)) {
                    $byType[$type] = self::add($byType[$type] ?? null, self::number($part->records), self::number($part->value_bani));
                }
            }

            $top[] = new ProcurementTop(
                key: $id,
                name: $named[$id]['name'] ?? $id,
                party: $named[$id]['party'] ?? null,
                place: $named[$id]['place'] ?? null,
                count: self::number($row->records),
                valueBani: self::number($row->value_bani),
                byKind: $byKind,
                byType: $byType,
            );
        }

        return $top;
    }

    /**
     * A record in full, by kind and id; null when there is none. A handful of queries whatever the record: the
     * row with its parties, CPV, procedure and lots; the labels of its SEAP terms; a contract's amendments.
     */
    public function find(string $kind, int $id): ?ProcurementRecordDetail
    {
        $row = $kind === ProcurementRecord::CONTRACT
            // In full, the procedure and lots are read whole, not only for their titles.
            ? SeapContract::query()->with([...array_diff(self::CONTRACT_RELATIONS, ['procedure:id,title', 'lots:id,contract_id,lot_no', 'lots.procedureLot:id,title']), 'procedure', 'lots.procedureLot'])->find($id)
            // A replaced acquisition is still found by its id, with the notice that replaced it.
            : SeapDirectAcquisition::query()->with([...self::ACQUISITION_RELATIONS, 'supersededBy:id,number'])->find($id);

        if ($row === null) {
            return null;
        }

        $columns = $row instanceof SeapContract ? self::CONTRACT_TERMS : self::ACQUISITION_TERMS;

        $procedure = $row instanceof SeapContract ? $row->procedure : null;
        $ids = [];

        foreach ($columns as $termKind => $column) {
            $ids[$termKind] = self::number($row->getAttribute($column));
        }

        // The procedure's status, when the contract came of one held.
        $ids['procedure_status'] = self::number($procedure?->getAttribute('status_id'));
        $ids = array_filter($ids);

        $labels = SeapTerm::query()->whereKey(array_values($ids))->pluck('label', 'id')->all();

        return new ProcurementRecordDetail(
            record: $row instanceof SeapContract ? ProcurementRecord::ofContract($row) : ProcurementRecord::ofAcquisition($row),
            row: $row,
            terms: array_filter(array_map(static fn (int $id): ?string => is_string($labels[$id] ?? null) ? $labels[$id] : null, $ids)),
            changes: $row instanceof SeapContract
                ? array_values(SeapContractChange::query()->with('currency:id,label')->where('award_notice_no', $row->award_notice_no)
                    ->where('contract_no', $row->contract_no)->orderBy('published_at')->get()->all())
                : [],
        );
    }

    /**
     * The records a filter names, as one list: kind, id, day, value, authority, CPV, contract type, supplier.
     * With $perSupplier a contract is a row per winner (so a supplier is ranked, or counted, by each it won);
     * otherwise once, its supplier column null.
     */
    private function rows(ProcurementFilter $filter, bool $perSupplier = false): QueryBuilder
    {
        $parts = $this->parts($filter, $perSupplier);
        $union = array_shift($parts) ?? $this->contracts($filter, $perSupplier)->whereRaw('1 = 0');

        foreach ($parts as $part) {
            $union->unionAll($part);
        }

        return $this->connection()->query()->fromSub($union, 'r');
    }

    /**
     * The records of each kind the filter names, a query apiece.
     *
     * @return list<QueryBuilder>
     */
    private function parts(ProcurementFilter $filter, bool $perSupplier = false): array
    {
        $parts = [];

        if ($filter->kind !== ProcurementRecord::DIRECT_ACQUISITION) {
            $parts[] = $this->contracts($filter, $perSupplier);
        }

        if ($filter->kind !== ProcurementRecord::CONTRACT) {
            $parts[] = $this->acquisitions($filter);
        }

        return $parts;
    }

    private function contracts(ProcurementFilter $filter, bool $perSupplier): QueryBuilder
    {
        $winners = SeapContract::WINNERS_TABLE;
        $query = $this->connection()->table((new SeapContract())->getTable() . ' as x')
            ->selectRaw('? as kind', [ProcurementRecord::CONTRACT])
            ->addSelect(['x.id as id', 'x.contract_date as day', 'x.value_bani as value_bani', 'x.authority_id as authority_id', 'x.cpv_code as cpv_code', 'x.contract_type_id as contract_type_id']);

        if ($perSupplier) {
            $query->join("{$winners} as w", 'w.contract_id', '=', 'x.id')->addSelect('w.party_id as supplier_id');
        } else {
            $query->selectRaw('null as supplier_id');
        }

        // A supplier is among the winners: the row's own winner when a row is per winner, else any of them.
        $won = fn (QueryBuilder $parties): \Closure => $perSupplier
            ? static fn (QueryBuilder $where): QueryBuilder => $where->whereIn('w.party_id', $parties)
            : static fn (QueryBuilder $where): QueryBuilder => $where->whereIn('x.id', static fn (QueryBuilder $in): QueryBuilder => $in
                ->select('contract_id')->from($winners)->whereIn('party_id', $parties));

        $this->narrow($query, $filter, 'x.contract_date', $won, static fn (QueryBuilder $parties): QueryBuilder => SeapContract::query()->toBase()
            ->from($winners)->select('contract_id')->whereIn('party_id', $parties));

        // A contract without its own title is titled by its lot or procedure: the text is looked for in all three.
        if ($filter->text !== null) {
            $text = $filter->text;
            $query->where(fn (QueryBuilder $where): QueryBuilder => $this->titled($where, 'x.title', $text)
                ->orWhereIn('x.id', fn (QueryBuilder $in): QueryBuilder => $in->select('contract_id')->from((new SeapContractLot())->getTable())
                    ->whereIn('procedure_lot_id', fn (QueryBuilder $lots): QueryBuilder => $this->titled($lots->select('id')->from((new SeapProcedureLot())->getTable()), 'title', $text)))
                ->orWhereIn('x.procedure_id', fn (QueryBuilder $in): QueryBuilder => $this->titled($in->select('id')->from((new SeapProcedure())->getTable()), 'title', $text)));
        }

        return $query;
    }

    private function acquisitions(ProcurementFilter $filter): QueryBuilder
    {
        // A replaced acquisition is not listed (its correction is); a suspect one is, but its value is not summed.
        $query = $this->connection()->table((new SeapDirectAcquisition())->getTable() . ' as y')
            ->selectRaw('? as kind', [ProcurementRecord::DIRECT_ACQUISITION])
            ->addSelect(['y.id as id', 'y.finalized_at as day'])
            ->selectRaw('case when y.value_suspect then null else y.value_bani end as value_bani')
            ->addSelect(['y.authority_id as authority_id', 'y.cpv_code as cpv_code', 'y.contract_type_id as contract_type_id', 'y.supplier_id as supplier_id'])
            ->whereNull('y.superseded_by_id');

        $this->narrow(
            $query,
            $filter,
            'y.finalized_at',
            static fn (QueryBuilder $parties): \Closure => static fn (QueryBuilder $where): QueryBuilder => $where->whereIn('y.supplier_id', $parties),
            static fn (QueryBuilder $parties): QueryBuilder => SeapDirectAcquisition::query()->toBase()->select('id')->whereIn('supplier_id', $parties),
        );

        if ($filter->text !== null) {
            $this->titled($query, 'y.title', $filter->text);
        }

        return $query;
    }

    /**
     * The filters both kinds share. $supplied says how a kind reads "a supplier among these parties" of a row;
     * $suppliedIds, which of its records have one.
     *
     * @param  \Closure(QueryBuilder): (\Closure(QueryBuilder): QueryBuilder)  $supplied
     * @param  \Closure(QueryBuilder): QueryBuilder  $suppliedIds
     */
    private function narrow(QueryBuilder $query, ProcurementFilter $filter, string $day, \Closure $supplied, \Closure $suppliedIds): void
    {
        $alias = explode('.', $day)[0];
        $table = $query->from;

        if ($filter->authority !== null) {
            $query->whereIn("{$alias}.authority_id", $this->partiesByCui($filter->authority));
        }

        if ($filter->supplier !== null) {
            $query->where($supplied($this->partiesByCui($filter->supplier)));
        }

        if ($filter->placed()) {
            $placed = $this->partiesIn($filter);
            $byAuthority = static fn (QueryBuilder $where): QueryBuilder => $where->whereIn("{$alias}.authority_id", $placed);

            match ($filter->side) {
                ProcurementFilter::SIDE_AUTHORITY => $query->where($byAuthority),
                ProcurementFilter::SIDE_SUPPLIER => $query->where($supplied($placed)),
                // Either side: the records each side's index finds, united — an OR of the two would read every
                // record — then, a contract read a row per winner, the rows whose own winner (or authority) is there.
                default => $query
                    ->whereIn("{$alias}.id", $this->connection()->query()->from(explode(' as ', self::text($table))[0])->select('id')
                        ->whereIn('authority_id', $placed)->union($suppliedIds($placed)))
                    ->where(static fn (QueryBuilder $where): QueryBuilder => $where->where($byAuthority)->orWhere($supplied($placed))),
            };
        }

        if ($filter->cpv !== null) {
            // Written without its check digit, the code is still one code: its eight digits and whichever digit SEAP gave
            // it — as a range, which the code's index reads (a LIKE would not, under the database's collation).
            str_contains($filter->cpv, '-')
                ? $query->where("{$alias}.cpv_code", $filter->cpv)
                : $query->whereBetween("{$alias}.cpv_code", [$filter->cpv . '-0', $filter->cpv . '-9']);
        }

        if ($filter->from !== null) {
            $query->where($day, '>=', $filter->from);
        }

        if ($filter->to !== null) {
            $query->where($day, '<=', $filter->to);
        }

        if ($filter->minBani !== null) {
            $query->where("{$alias}.value_bani", '>=', $filter->minBani);
        }

        if ($filter->maxBani !== null) {
            $query->where("{$alias}.value_bani", '<=', $filter->maxBani);
        }
    }

    /**
     * A title containing the text, case and diacritics aside — on Postgres through the title's trigram index.
     *
     * @param  literal-string  $column
     */
    private function titled(QueryBuilder $query, string $column, string $text): QueryBuilder
    {
        $like = '%' . addcslashes($text, '%_\\') . '%';
        $sql = $this->connection()->getDriverName() === 'pgsql'
            ? "kern_unaccent(lower({$column})) like kern_unaccent(lower(?)) escape '\\'"
            : "lower({$column}) like lower(?) escape '\\'";

        return $query->whereRaw($sql, [$like]);
    }

    private function partiesByCui(string $cui): QueryBuilder
    {
        return SeapParty::query()->toBase()->select('id')->where('cui', $cui);
    }

    /** The parties placed in the filter's county and/or locality. */
    private function partiesIn(ProcurementFilter $filter): QueryBuilder
    {
        $places = PlaceName::query()->toBase()->select('id')
            ->when($filter->county !== null, static fn (QueryBuilder $in): QueryBuilder => $in->where('county_siruta_code', $filter->county))
            ->when($filter->locality !== null, static fn (QueryBuilder $in): QueryBuilder => $in->where('locality_siruta_code', $filter->locality));

        return SeapParty::query()->toBase()->select('id')->whereIn('place_name_id', $places);
    }

    /** The rows with the locality their authority is in, as `locality_code`. */
    private function byLocality(QueryBuilder $rows): QueryBuilder
    {
        $parties = (new SeapParty())->getTable();
        $places = (new PlaceName())->getTable();

        return $this->connection()->query()
            ->fromSub($rows->select(['r.*'])->addSelect('p.locality_siruta_code as locality_code')
                ->join("{$parties} as s", 's.id', '=', 'r.authority_id')
                ->join("{$places} as p", 'p.id', '=', 's.place_name_id'), 'l');
    }

    /**
     * The names of what was ranked: a party with where it is, a CPV code's label, a locality's SIRUTA name.
     *
     * @param  list<string>  $keys
     * @return array<string, array{name: string, party?: SeapParty, place?: PlaceName|null}>
     */
    private function named(string $by, array $keys): array
    {
        return match ($by) {
            self::BY_CPV => SeapCpvCode::query()->whereKey($keys)->pluck('label', 'code')
                ->map(static fn (mixed $label): array => ['name' => self::text($label)])->all(),
            self::BY_LOCALITY => TerritorialUnit::query()->whereIn('siruta_code', array_map('intval', $keys))->get()
                ->mapWithKeys(static fn (TerritorialUnit $unit): array => [(string) $unit->siruta_code => ['name' => $unit->name]])->all(),
            default => SeapParty::query()->with(['place.county', 'place.locality'])->whereKey(array_map('intval', $keys))->get()
                ->mapWithKeys(static fn (SeapParty $party): array => [(string) $party->id => ['name' => $party->name, 'party' => $party, 'place' => $party->place]])->all(),
        };
    }

    /**
     * @param  array{count: int, value_bani: int}|null  $sum
     * @return array{count: int, value_bani: int}
     */
    private static function add(?array $sum, int $count, int $valueBani): array
    {
        return ['count' => ($sum['count'] ?? 0) + $count, 'value_bani' => ($sum['value_bani'] ?? 0) + $valueBani];
    }

    /**
     * The months summed by year (`YYYY-MM` → `YYYY`), in order.
     *
     * @param  list<array{period: string, count: int, value_bani: int}>  $months
     * @return list<array{period: string, count: int, value_bani: int}>
     */
    private static function years(array $months): array
    {
        $years = [];

        foreach ($months as $month) {
            $year = substr($month['period'], 0, 4);
            $years[$year] = ['period' => $year, ...self::add($years[$year] ?? null, $month['count'], $month['value_bani'])];
        }

        return array_values($years);
    }

    /**
     * The list's records summed by a period of their day.
     *
     * @param  literal-string  $period  the SQL that reads a record's day as its period
     * @return list<array{period: string, count: int, value_bani: int}>
     */
    private function periods(QueryBuilder $rows, string $period): array
    {
        return array_values($rows->selectRaw("{$period} as period, count(*) as n, coalesce(sum(value_bani), 0) as v")
            ->whereNotNull('day')->groupByRaw($period)->orderByRaw($period)->get()
            ->map(static fn (object $row): array => [
                'period' => (string) ($row->period ?? ''),
                'count' => (int) ($row->n ?? 0),
                'value_bani' => (int) ($row->v ?? 0),
            ])->all());
    }

    /**
     * The records a page names, in its order.
     *
     * @param  list<object{kind: string, id: int|string}>  $slice
     * @return list<ProcurementRecord>
     */
    private function load(array $slice): array
    {
        $ids = static fn (string $kind): array => array_map(
            static fn (object $row): int => (int) $row->id,
            array_values(array_filter($slice, static fn (object $row): bool => $row->kind === $kind)),
        );
        $contracts = SeapContract::query()->with(self::CONTRACT_RELATIONS)
            ->whereKey($ids(ProcurementRecord::CONTRACT))->get()->keyBy('id');
        $acquisitions = SeapDirectAcquisition::query()->with(self::ACQUISITION_RELATIONS)
            ->whereKey($ids(ProcurementRecord::DIRECT_ACQUISITION))->get()->keyBy('id');

        return array_values(array_filter(array_map(static function (object $row) use ($contracts, $acquisitions): ?ProcurementRecord {
            if ($row->kind === ProcurementRecord::CONTRACT) {
                $contract = $contracts->get((int) $row->id);

                return $contract === null ? null : ProcurementRecord::ofContract($contract);
            }

            $acquisition = $acquisitions->get((int) $row->id);

            return $acquisition === null ? null : ProcurementRecord::ofAcquisition($acquisition);
        }, $slice)));
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function number(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function connection(): Connection
    {
        return (new SeapContract())->getConnection();
    }
}
