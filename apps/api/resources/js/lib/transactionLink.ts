/**
 * A view of the transactions list, as another screen links to it — "these are the rows behind that
 * figure".
 *
 * Carried in the address rather than in shared memory, so the link is an ordinary link: it opens in a
 * new tab, survives being copied, and a screen that sends one needs to know nothing about how the list
 * remembers its filters. The list reads it once on arrival, takes it as its filters, and drops it from
 * the address so a refresh afterwards keeps whatever the person changed.
 *
 * Every value is checked on the way in: it is the address bar, and anything can be typed there.
 */
export interface TransactionLink {
    from?: string;
    to?: string;
    /** Three capital letters. */
    currency?: string;
    direction?: 'IN' | 'OUT';
    /** Part of a payee's name, as the list's own search box takes it. */
    counterparty?: string;
    /** One account, by id. */
    account?: string;
    /** One category of income or spending, by code; the server checks it against its catalogue. */
    category?: string;
}

const PATH = '/wallet/transactions';
const DATE = /^\d{4}-\d{2}-\d{2}$/;
const CURRENCY = /^[A-Z]{3}$/;
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;
const CATEGORY = /^[A-Z][A-Z0-9_]{1,63}$/;
/** The longest search the server accepts. */
export const COUNTERPARTY_MAX = 120;

/** The address of the list narrowed to `link`. */
export function transactionsHref(link: TransactionLink): string {
    const query = new URLSearchParams();

    for (const [key, value] of Object.entries(link)) {
        if (typeof value === 'string' && value !== '') {
            query.set(key, value);
        }
    }

    const search = query.toString();

    return search === '' ? PATH : `${PATH}?${search}`;
}

/** What an address asks the list to show, or null when it asks for nothing it can read. */
export function readTransactionLink(search: string): TransactionLink | null {
    const query = new URLSearchParams(search);
    const link: TransactionLink = {};

    const from = query.get('from');
    const to = query.get('to');
    const currency = query.get('currency');
    const direction = query.get('direction');
    const counterparty = query.get('counterparty')?.trim();
    const account = query.get('account');
    const category = query.get('category');

    if (from !== null && DATE.test(from)) {
        link.from = from;
    }

    if (to !== null && DATE.test(to)) {
        link.to = to;
    }

    if (currency !== null && CURRENCY.test(currency)) {
        link.currency = currency;
    }

    if (direction === 'IN' || direction === 'OUT') {
        link.direction = direction;
    }

    if (counterparty !== undefined && counterparty !== '' && counterparty.length <= COUNTERPARTY_MAX) {
        link.counterparty = counterparty;
    }

    if (account !== null && UUID.test(account)) {
        link.account = account;
    }

    if (category !== null && CATEGORY.test(category)) {
        link.category = category;
    }

    return Object.keys(link).length === 0 ? null : link;
}

/** The first and last day of a `2026-03` month, as the list's date filter takes them. */
export function monthDates(month: string): { from: string; to: string } {
    const [year, monthNumber] = month.split('-').map(Number);
    // Day 0 of the next month is the last day of this one, leap years included.
    const lastDay = new Date(Date.UTC(year ?? 0, monthNumber ?? 1, 0)).getUTCDate();

    return { from: `${month}-01`, to: `${month}-${String(lastDay).padStart(2, '0')}` };
}
