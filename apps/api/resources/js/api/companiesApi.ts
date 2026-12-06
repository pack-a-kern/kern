import { apiRequest } from '../lib/http';
import { type CompaniesStatus, parseCompaniesStatus } from '../types/companies';

/**
 * `GET /api/v1/companies/status` — every source of the company register that has run, with its latest runs,
 * and each table's size. Served by kern/companies, mounted in routes/api.php for super administrators only
 * (`operations.run`).
 */
export async function getCompaniesStatus(): Promise<CompaniesStatus> {
    return parseCompaniesStatus(JSON.parse(await apiRequest('/v1/companies/status')));
}

/**
 * Where the evidence copy of a run's file downloads from — the file exactly as it was read, streamed by the
 * server. A plain link: the session cookie authenticates it like any other page request.
 */
export function evidenceDownloadUrl(runId: string): string {
    return `/api/v1/companies/status/runs/${encodeURIComponent(runId)}/evidence`;
}
