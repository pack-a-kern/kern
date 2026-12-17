import { nullableStr, num, obj, rows, str } from './json';

/** One kind of income from one payer into one account, as the line counted it. */
export interface IncomeSource {
    categoryCode: string;
    payer: string | null;
    /** The bond or share a payout was posted to: names a row whose statement line names no payer. */
    instrument: string | null;
    /** The account it was paid into; null, like the name, when the transaction is no longer in the ledger. */
    accountId: string | null;
    /** Null when the transaction behind it was edited or deleted since: still counted, until the year is recomputed. */
    accountName: string | null;
    /** The account's kind: the general one is named by the screen, not by what is stored. */
    accountKind: string | null;
    count: number;
    ronMinor: number;
}

/** Null when the line was computed before lines recorded what they counted. */
export type IncomeSourcesAnswer = { sources: IncomeSource[] } | null;

/** One kind of income, its payers largest first, with what they add up to. */
export interface IncomeSourceGroup {
    categoryCode: string;
    ronMinor: number;
    sources: IncomeSource[];
}

export function parseIncomeSources(body: unknown): IncomeSourcesAnswer {
    const row = obj(body);

    if (row.sources === null || !Array.isArray(row.sources)) {
        return null;
    }

    return {
        sources: rows(row.sources).map((source) => ({
            categoryCode: str(source, 'category_code'),
            payer: nullableStr(source, 'payer'),
            instrument: nullableStr(source, 'instrument'),
            accountId: nullableStr(source, 'account_id'),
            accountName: nullableStr(source, 'account_id') === null ? null : str(source, 'account_name'),
            accountKind: nullableStr(source, 'account_kind'),
            count: num(source, 'count'),
            ronMinor: num(source, 'ron_minor'),
        })),
    };
}

/**
 * Payers under their kind of income, the largest kind first: the list is read for what most of the figure is.
 * Within a kind the server's order — the largest payer first — is kept.
 */
export function groupIncomeSources(sources: IncomeSource[]): IncomeSourceGroup[] {
    const groups = new Map<string, IncomeSourceGroup>();

    for (const source of sources) {
        const group = groups.get(source.categoryCode) ?? {
            categoryCode: source.categoryCode,
            ronMinor: 0,
            sources: [],
        };
        group.ronMinor += source.ronMinor;
        group.sources.push(source);
        groups.set(source.categoryCode, group);
    }

    return [...groups.values()].sort((a, b) => b.ronMinor - a.ronMinor);
}
