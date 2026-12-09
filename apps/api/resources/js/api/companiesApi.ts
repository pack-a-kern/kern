import { apiRequest } from '../lib/http';
import { obj, str } from '../lib/json';
import {
    type AccessAccountDetail,
    type AccessOverview,
    type KeyApiReference,
    parseAccessAccountDetail,
    parseAccessOverview,
    parseKeyApiReference,
} from '../types/companiesAccess';
import {
    type CompaniesStatus,
    type CompanySourceFiles,
    parseCompaniesStatus,
    parseCompanySourceFiles,
} from '../types/companies';
import {
    type CompanyProfile,
    type CompanySummary,
    type ProcurementPage,
    parseCompanyProfile,
    parseCompanySearch,
    parseProcurementPage,
} from '../types/companyRegister';

/**
 * `GET /api/v1/companies/status` — every source of the company register that has run, with its latest runs,
 * and each table's size. Served by kern/companies, mounted in routes/api.php behind `companies.view`.
 */
export async function getCompaniesStatus(): Promise<CompaniesStatus> {
    return parseCompaniesStatus(JSON.parse(await apiRequest('/v1/companies/status')));
}

/**
 * `GET /api/v1/companies/status/sources/{source}/files?page=` — every file a source keeps a copy of, newest
 * first, a page at a time; the page size is the package's own, read back from the answer.
 */
export async function getSourceFiles(source: string, page: number): Promise<CompanySourceFiles> {
    const query = new URLSearchParams({ page: String(page) }).toString();

    return parseCompanySourceFiles(
        JSON.parse(await apiRequest(`/v1/companies/status/sources/${encodeURIComponent(source)}/files?${query}`)),
    );
}

/**
 * Where the evidence copy of a run's file downloads from — the file exactly as it was read, streamed by the
 * server. A plain link: the session cookie authenticates it like any other page request.
 */
export function evidenceDownloadUrl(runId: string): string {
    return `/api/v1/companies/status/runs/${encodeURIComponent(runId)}/evidence`;
}

/** `GET /api/v1/companies?q=` — companies by name (spelling forgiven) or by CUI. */
export async function searchCompanies(term: string): Promise<CompanySummary[]> {
    return parseCompanySearch(
        JSON.parse(await apiRequest(`/v1/companies?${new URLSearchParams({ q: term }).toString()}`)),
    );
}

/** `GET /api/v1/companies/{cui}` — one company's public record in full. */
export async function getCompanyProfile(cui: string): Promise<CompanyProfile> {
    return parseCompanyProfile(JSON.parse(await apiRequest(`/v1/companies/${encodeURIComponent(cui)}`)));
}

/** The filters the procurement list takes; empty ones are left out of the request. */
export interface ProcurementQuery {
    q?: string;
    kind?: string;
    from?: string;
    to?: string;
    page: number;
}

/**
 * `GET /api/v1/companies/procurement` — contracts and direct acquisitions, newest first, a page at a time. The
 * page size is the server's own (the package's, not the application's list sizes), read back from the answer.
 */
export async function listProcurement(query: ProcurementQuery): Promise<ProcurementPage> {
    const params = new URLSearchParams({ page: String(query.page) });

    for (const key of ['q', 'kind', 'from', 'to'] as const) {
        const value = query[key];

        if (value !== undefined && value !== '') {
            params.set(key, value);
        }
    }

    return parseProcurementPage(JSON.parse(await apiRequest(`/v1/companies/procurement?${params.toString()}`)));
}

/** `GET /api/v1/companies/access` — the plans and the API accounts, with key counts and usage. */
export async function getAccessOverview(): Promise<AccessOverview> {
    return parseAccessOverview(JSON.parse(await apiRequest('/v1/companies/access')));
}

/** `GET /api/v1/companies/access/accounts/{id}` — one account, its keys (never a secret) and its daily usage. */
export async function getKeyApiReference(): Promise<KeyApiReference> {
    return parseKeyApiReference(JSON.parse(await apiRequest('/v1/companies/access/reference')));
}

export async function getAccessAccount(id: string): Promise<AccessAccountDetail> {
    return parseAccessAccountDetail(
        JSON.parse(await apiRequest(`/v1/companies/access/accounts/${encodeURIComponent(id)}`)),
    );
}

/** What a plan is saved with; a null limit is none. */
export interface PlanInput {
    name: string;
    monthlyPriceBani: number | null;
    requestsPerMinute: number | null;
    requestsPerDay: number | null;
    keysPerAccount: number | null;
}

/** `POST /api/v1/companies/access/plans`, or `PUT …/plans/{id}` when `id` is given. */
export async function savePlan(input: PlanInput, id?: string): Promise<void> {
    await apiRequest(
        id === undefined ? '/v1/companies/access/plans' : `/v1/companies/access/plans/${encodeURIComponent(id)}`,
        { method: id === undefined ? 'POST' : 'PUT', body: { ...input } },
    );
}

/** `POST /api/v1/companies/access/plans/{id}/default` — the plan a new account starts on. */
export async function makeDefaultPlan(id: string): Promise<void> {
    await apiRequest(`/v1/companies/access/plans/${encodeURIComponent(id)}/default`, { method: 'POST' });
}

/** `DELETE /api/v1/companies/access/plans/{id}` — refused for the default plan and a plan accounts are on. */
export async function deletePlan(id: string): Promise<void> {
    await apiRequest(`/v1/companies/access/plans/${encodeURIComponent(id)}`, { method: 'DELETE' });
}

/** `POST /api/v1/companies/access/accounts`, or `PUT …/accounts/{id}` when `id` is given. Returns the account's id. */
export async function saveAccount(input: { name: string; planId: string }, id?: string): Promise<string> {
    if (id !== undefined) {
        await apiRequest(`/v1/companies/access/accounts/${encodeURIComponent(id)}`, { method: 'PUT', body: input });

        return id;
    }

    return str(
        obj(JSON.parse(await apiRequest('/v1/companies/access/accounts', { method: 'POST', body: input }))),
        'id',
    );
}

/** `POST` or `DELETE /api/v1/companies/access/accounts/{id}/block` — every key of the account refused, or allowed again. */
export async function setAccountBlocked(id: string, blocked: boolean): Promise<void> {
    await apiRequest(`/v1/companies/access/accounts/${encodeURIComponent(id)}/block`, {
        method: blocked ? 'POST' : 'DELETE',
    });
}

/** `DELETE /api/v1/companies/access/accounts/{id}` — the account, its keys and its usage. */
export async function deleteAccount(id: string): Promise<void> {
    await apiRequest(`/v1/companies/access/accounts/${encodeURIComponent(id)}`, { method: 'DELETE' });
}

/**
 * `POST /api/v1/companies/access/accounts/{id}/keys` — a new key. Its secret is in this one answer and cannot be
 * read again: only its hash is stored. Whatever calls this owns showing it once.
 */
export async function issueApiKey(accountId: string, name: string): Promise<string> {
    const answer = obj(
        JSON.parse(
            await apiRequest(`/v1/companies/access/accounts/${encodeURIComponent(accountId)}/keys`, {
                method: 'POST',
                body: { name },
            }),
        ),
    );

    return str(answer, 'secret');
}

/** `DELETE /api/v1/companies/access/accounts/{id}/keys/{key}` — the key stops working at once. */
export async function revokeApiKey(accountId: string, keyId: string): Promise<void> {
    await apiRequest(
        `/v1/companies/access/accounts/${encodeURIComponent(accountId)}/keys/${encodeURIComponent(keyId)}`,
        { method: 'DELETE' },
    );
}
