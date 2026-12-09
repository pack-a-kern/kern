import { bool, nullableNum, nullableStr, num, obj, str } from '../lib/json';

/**
 * Shapes returned by kern/companies' status route (`/api/v1/companies/status`, mounted in
 * apps/api/routes/api.php) — the company register's ingestion state. A run names the published file it read
 * (id, name, original address, size, date) and whether a copy of it is kept; the storage key itself is never
 * sent — the copy is downloaded by the run's id. A missing figure is null, never zero.
 */

/** One run of a source. */
export interface CompanySourceRun {
    id: string;
    status: string;
    startedAt: string;
    finishedAt: string | null;
    durationSeconds: number | null;
    rowsWritten: number;
    bytes: number | null;
    resourceId: string | null;
    resourceName: string | null;
    resourceUrl: string | null;
    resourceModifiedAt: string | null;
    hasEvidence: boolean;
    message: string | null;
}

/** A source: its newest run, its latest success (which may be older), and its latest few runs. */
export interface CompanySourceState {
    source: string;
    /** `references` for a part of the reference data every other import needs, shown together; else null. */
    group: string | null;
    latest: CompanySourceRun;
    lastSuccess: CompanySourceRun | null;
    recent: CompanySourceRun[];
    /** How many files the source keeps a copy of — every run that kept one. */
    files: number;
}

/** One page of the files a source keeps, newest first, and how many there are. */
export interface CompanySourceFiles {
    files: CompanySourceRun[];
    page: number;
    perPage: number;
    total: number;
}

/** The overview: each source that has run, and the size of each table. */
export interface CompaniesStatus {
    sources: CompanySourceState[];
    tables: Record<string, number>;
    /** The sizes are Postgres's planner estimates (a few percent off), not exact counts. */
    tablesEstimated: boolean;
}

function parseRun(row: Record<string, unknown>): CompanySourceRun {
    return {
        id: str(row, 'id'),
        status: str(row, 'status'),
        startedAt: str(row, 'started_at'),
        finishedAt: nullableStr(row, 'finished_at'),
        durationSeconds: nullableNum(row, 'duration_seconds'),
        rowsWritten: num(row, 'rows_written'),
        bytes: nullableNum(row, 'bytes'),
        resourceId: nullableStr(row, 'resource_id'),
        resourceName: nullableStr(row, 'resource_name'),
        resourceUrl: nullableStr(row, 'resource_url'),
        resourceModifiedAt: nullableStr(row, 'resource_modified_at'),
        hasEvidence: bool(row, 'has_evidence'),
        message: nullableStr(row, 'message'),
    };
}

export function parseCompaniesStatus(payload: unknown): CompaniesStatus {
    const body = obj(payload);
    const tables = obj(body.tables);

    return {
        sources: (Array.isArray(body.sources) ? body.sources : []).map((entry): CompanySourceState => {
            const row = obj(entry);

            return {
                source: str(row, 'source'),
                group: nullableStr(row, 'group'),
                latest: parseRun(obj(row.latest)),
                lastSuccess: row.last_success === null ? null : parseRun(obj(row.last_success)),
                recent: (Array.isArray(row.recent) ? row.recent : []).map((run) => parseRun(obj(run))),
                files: num(row, 'files'),
            };
        }),
        tables: Object.fromEntries(Object.keys(tables).map((key) => [key, num(tables, key)])),
        tablesEstimated: bool(body, 'tables_estimated'),
    };
}

export function parseCompanySourceFiles(payload: unknown): CompanySourceFiles {
    const body = obj(payload);

    return {
        files: (Array.isArray(body.files) ? body.files : []).map((run) => parseRun(obj(run))),
        page: num(body, 'page'),
        perPage: num(body, 'per_page'),
        total: num(body, 'total'),
    };
}
