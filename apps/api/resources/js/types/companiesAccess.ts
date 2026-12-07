import { bool, nullableNum, nullableStr, num, obj, rows, str } from '../lib/json';

/** A plan an API account is on (ADR 0033 §6). Null is no limit; the price is only shown. */
export interface AccessPlan {
    id: string;
    name: string;
    monthlyPriceBani: number | null;
    requestsPerMinute: number | null;
    requestsPerDay: number | null;
    /** How many keys an account on it may hold at once. */
    keysPerAccount: number | null;
    isDefault: boolean;
}

export interface AccessAccount {
    id: string;
    kind: string;
    name: string;
    plan: { id: string; name: string };
    blockedAt: string | null;
    createdAt: string;
}

export interface AccessOverview {
    plans: (AccessPlan & { accounts: number })[];
    accounts: (AccessAccount & { keys: number; requestsToday: number; requestsWindow: number })[];
    usageDays: number;
}

/** A key as the admin sees it: never its secret. */
export interface AccessKey {
    id: string;
    name: string;
    lastUsedAt: string | null;
    createdAt: string;
}

export interface AccessAccountDetail {
    account: AccessAccount;
    keys: AccessKey[];
    plans: AccessPlan[];
    requestsToday: number;
    requestsWindow: number;
    usageDays: number;
    /** Requests on each day of the window, oldest first, today last; a quiet day is 0. */
    usageByDay: { day: string; requests: number }[];
}

function parsePlan(row: Record<string, unknown>): AccessPlan {
    return {
        id: str(row, 'id'),
        name: str(row, 'name'),
        monthlyPriceBani: nullableNum(row, 'monthlyPriceBani'),
        requestsPerMinute: nullableNum(row, 'requestsPerMinute'),
        requestsPerDay: nullableNum(row, 'requestsPerDay'),
        keysPerAccount: nullableNum(row, 'keysPerAccount'),
        isDefault: bool(row, 'isDefault'),
    };
}

function parseAccount(row: Record<string, unknown>): AccessAccount {
    const plan = obj(row.plan);

    return {
        id: str(row, 'id'),
        kind: str(row, 'kind'),
        name: str(row, 'name'),
        plan: { id: str(plan, 'id'), name: str(plan, 'name') },
        blockedAt: nullableStr(row, 'blockedAt'),
        createdAt: str(row, 'createdAt'),
    };
}

export function parseAccessOverview(value: unknown): AccessOverview {
    const row = obj(value);

    return {
        plans: rows(row.plans).map((plan) => ({ ...parsePlan(plan), accounts: num(plan, 'accounts') })),
        accounts: rows(row.accounts).map((account) => ({
            ...parseAccount(account),
            keys: num(account, 'keys'),
            requestsToday: num(account, 'requestsToday'),
            requestsWindow: num(account, 'requestsWindow'),
        })),
        usageDays: num(row, 'usageDays'),
    };
}

export function parseAccessAccountDetail(value: unknown): AccessAccountDetail {
    const row = obj(value);

    return {
        account: parseAccount(obj(row.account)),
        keys: rows(row.keys).map((key) => ({
            id: str(key, 'id'),
            name: str(key, 'name'),
            lastUsedAt: nullableStr(key, 'lastUsedAt'),
            createdAt: str(key, 'createdAt'),
        })),
        plans: rows(row.plans).map(parsePlan),
        requestsToday: num(row, 'requestsToday'),
        requestsWindow: num(row, 'requestsWindow'),
        usageDays: num(row, 'usageDays'),
        usageByDay: rows(row.usageByDay).map((day) => ({ day: str(day, 'day'), requests: num(day, 'requests') })),
    };
}

/** One endpoint of the key API, as the server reads it from its routes and docblocks (`KeyApiReference`). */
export interface KeyApiEndpoint {
    method: string;
    path: string;
    description: string;
    pathParameters: { name: string; pattern: string | null }[];
    queryParameters: string[];
}

export interface KeyApiReference {
    /** Where the application answers, for the examples. */
    origin: string;
    groups: { title: string; description: string; endpoints: KeyApiEndpoint[] }[];
}

function strings(value: unknown): string[] {
    return Array.isArray(value) ? value.filter((item): item is string => typeof item === 'string') : [];
}

export function parseKeyApiReference(value: unknown): KeyApiReference {
    const row = obj(value);

    return {
        origin: str(row, 'origin'),
        groups: rows(row.groups).map((group) => ({
            title: str(group, 'title'),
            description: str(group, 'description'),
            endpoints: rows(group.endpoints).map((endpoint) => ({
                method: str(endpoint, 'method'),
                path: str(endpoint, 'path'),
                description: str(endpoint, 'description'),
                pathParameters: rows(endpoint.path_parameters).map((parameter) => ({
                    name: str(parameter, 'name'),
                    pattern: nullableStr(parameter, 'pattern'),
                })),
                queryParameters: strings(endpoint.query_parameters),
            })),
        })),
    };
}
