<?php

declare(strict_types=1);

namespace Kern\Companies\Queries;

use Kern\Companies\Config\StatusConfig;
use Kern\Companies\Enums\RunStatus;
use Kern\Companies\Enums\SourceName;
use Kern\Companies\Ingestion\CompanyStandings;
use Kern\Companies\Models\CaenCode;
use Kern\Companies\Models\Company;
use Kern\Companies\Models\CompanyCaen;
use Kern\Companies\Models\CompanyCase;
use Kern\Companies\Models\CompanyFinancial;
use Kern\Companies\Models\CompanyTaxStatus;
use Kern\Companies\Models\Payer;
use Kern\Companies\Models\SeapContract;
use Kern\Companies\Models\SeapDirectAcquisition;
use Kern\Companies\Models\SourceRun;
use Kern\Companies\Models\TerritorialUnit;
use Kern\Companies\Reference\ReferenceData;
use Kern\Companies\Support\Value;

/**
 * The state of the record for an operator to see (ADR 0032): for each source that has run, its latest
 * attempt and its latest success — when, what standing, how much it wrote, which published file and where
 * that file is kept as evidence — with each source's latest few runs, how many files it keeps, and the current
 * size of each table; and, a page at a time, every file a source keeps. A source that is part of the reference
 * data ({@see ReferenceData}) names that group, so a screen can show them as one. A fixed handful of queries,
 * flat as sources, runs and rows grow, so it is cheap to call from an admin screen.
 */
final readonly class SourceStatus
{
    public function __construct(private StatusConfig $config, private CompanyStandings $standings)
    {
    }

    /**
     * Four queries, whatever the number of sources or the size of the tables: each source's latest runs (its
     * newest `recentRuns`, numbered per source in one pass), each source's latest success (which may be older
     * than those), how many files each keeps, and the size estimates.
     *
     * @return array{sources: list<array<string, mixed>>, tables: array<string, int>, tables_estimated: bool}
     */
    public function overview(): array
    {
        $runs = (new SourceRun())->getTable();

        $recent = SourceRun::query()
            ->fromSub(
                // Then by id, time-ordered: a step skipped in a moment and the next one start in the same second (times are
                // kept to the second), and the newest must win — not whichever the database returns first.
                SourceRun::query()->select('*')->selectRaw('row_number() over (partition by source order by started_at desc, id desc) as recent_rank'),
                $runs,
            )
            ->where('recent_rank', '<=', $this->config->recentRuns)
            ->orderBy('source')
            ->orderBy('recent_rank')
            ->get();

        /** @var literal-string $latestSuccess the runs table's own name, no input */
        $latestSuccess = "r.started_at = (select max(s.started_at) from {$runs} s where s.source = r.source and s.status = ?)";

        // Two successes in one second both match; in id order, keyBy keeps the last — the newest.
        $successes = SourceRun::query()
            ->from($runs, 'r')
            ->where('r.status', RunStatus::Success->value)
            ->whereRaw($latestSuccess, [RunStatus::Success->value])
            ->orderBy('r.id')
            ->get(['r.*'])
            ->keyBy('source');

        /** @var array<string, int> $files */
        $files = SourceRun::query()
            ->whereNotNull('evidence_key')
            ->groupBy('source')
            ->selectRaw('source, count(*) as kept')
            ->pluck('kept', 'source')
            ->map(static fn (mixed $kept): int => Value::int($kept))
            ->all();

        $sources = [];

        foreach ($recent->groupBy('source') as $source => $group) {
            $success = $successes->get($source);

            $sources[] = [
                'source' => (string) $source,
                'group' => in_array(SourceName::tryFrom((string) $source), ReferenceData::SOURCES, true) ? 'references' : null,
                'latest' => self::run($group->firstOrFail()),
                'last_success' => $success instanceof SourceRun ? self::run($success) : null,
                'recent' => $group->map(self::run(...))->values()->all(),
                'files' => $files[(string) $source] ?? 0,
            ];
        }

        return ['sources' => $sources, ...$this->sizes()];
    }

    /**
     * The files a source keeps a copy of — every run that kept one, newest first — a page at a time, with how
     * many there are. Two queries: the page and the count.
     *
     * @return array{files: list<array<string, mixed>>, page: int, per_page: int, total: int}
     */
    public function files(SourceName $source, int $page): array
    {
        $kept = SourceRun::query()->where('source', $source->value)->whereNotNull('evidence_key');
        $perPage = $this->config->filesPerPage;

        return [
            'files' => array_values((clone $kept)
                ->orderByDesc('started_at')
                // A stable order across pages: two runs in one second would otherwise swap between them.
                ->orderByDesc('id')
                ->forPage($page, $perPage)
                ->get()
                ->map(self::run(...))
                ->all()),
            'page' => $page,
            'per_page' => $perPage,
            'total' => $kept->count(),
        ];
    }

    /**
     * One run as the status shows it: what it read (the file by id, name, address, size and date), what it
     * wrote, how long it took, and whether a copy of the file is kept to be downloaded.
     *
     * @return array<string, mixed>
     */
    private static function run(SourceRun $run): array
    {
        return [
            'id' => $run->id,
            'status' => $run->status->value,
            'started_at' => $run->started_at->toIso8601String(),
            'finished_at' => $run->finished_at?->toIso8601String(),
            'duration_seconds' => $run->finished_at === null ? null : (int) abs($run->started_at->diffInSeconds($run->finished_at)),
            'rows_written' => $run->rows_written,
            'bytes' => $run->bytes,
            'resource_id' => $run->resource_id,
            'resource_name' => $run->resource_name,
            'resource_url' => $run->resource_url,
            'resource_modified_at' => $run->resource_modified_at?->toIso8601String(),
            'has_evidence' => $run->evidence_key !== null,
            'message' => $run->message,
        ];
    }

    /**
     * Each table's size. On Postgres, one catalogue read for all of them — never `count(*)`, which reads a
     * table whole: these hold millions of rows, and one being refilled after it was emptied is exactly when
     * an exact count is slowest. The planner's estimate (`pg_class.reltuples`, a few percent off, refreshed by
     * every analyse), or the live count the statistics collector keeps where there is no estimate yet.
     * Elsewhere (the SQLite suite) the counts are exact. Beside them, the active companies, as counted at the last
     * full standings refresh ({@see CompanyStandings::activeCount()}), null while none is kept.
     *
     * @return array{tables: array<string, int>, tables_estimated: bool, active_companies: int|null}
     */
    public function sizes(): array
    {
        $tables = [
            'companies' => (new Company())->getTable(),
            'caen_codes' => (new CaenCode())->getTable(),
            'territorial_units' => (new TerritorialUnit())->getTable(),
            'court_cases' => (new CompanyCase())->getTable(),
            'procurement' => (new SeapContract())->getTable(),
            'direct_acquisitions' => (new SeapDirectAcquisition())->getTable(),
            'tax_status' => (new CompanyTaxStatus())->getTable(),
            'payers' => (new Payer())->getTable(),
            'financials' => (new CompanyFinancial())->getTable(),
            'authorized_caen' => (new CompanyCaen())->getTable(),
        ];

        $connection = (new Company())->getConnection();

        // The register's live companies, not every one it ever held: kept from the last full refresh.
        $active = $this->standings->activeCount();

        if ($connection->getDriverName() !== 'pgsql') {
            return ['tables' => array_map(static fn (string $table): int => $connection->table($table)->count(), $tables), 'tables_estimated' => false, 'active_companies' => $active];
        }

        $placeholders = implode(', ', array_fill(0, count($tables), '?'));

        // The planner's estimate, or — for a table not analysed since it was created or emptied (reltuples -1),
        // which may be filling with millions of rows that very moment — the statistics collector's live count.
        // Both are maintained by Postgres as rows are written; neither reads the table.
        /** @var array<string, int> $estimates */
        $estimates = collect($connection->select(
            "select c.relname as name,
                    case when c.reltuples >= 0 then c.reltuples::bigint else coalesce(s.n_live_tup, 0) end as estimate
               from pg_class c
               join pg_namespace n on n.oid = c.relnamespace
               left join pg_stat_user_tables s on s.relid = c.oid
              where n.nspname = current_schema() and c.relkind = 'r' and c.relname in ({$placeholders})",
            array_values($tables),
        ))->mapWithKeys(static fn (object $row): array => [Value::text(get_object_vars($row)['name'] ?? null) => Value::int(get_object_vars($row)['estimate'] ?? null)])->all();

        return ['tables' => array_map(static fn (string $table): int => $estimates[$table] ?? 0, $tables), 'tables_estimated' => true, 'active_companies' => $active];
    }
}
