import { describe, expect, it } from 'vitest';
import { monthDates, readTransactionLink, transactionsHref } from '../transactionLink';

describe('a link to the transactions list', () => {
    it('reads back what it was written as', () => {
        const link = {
            from: '2026-03-01',
            to: '2026-03-31',
            currency: 'RON',
            direction: 'OUT' as const,
            counterparty: 'Mega & Co',
            account: '01a00000-0000-7000-8000-000000000001',
            category: 'PUBLIC_DEBT_INCOME',
        };

        const href = transactionsHref(link);

        expect(href.startsWith('/wallet/transactions?')).toBe(true);
        expect(readTransactionLink(href.slice(href.indexOf('?')))).toEqual(link);
    });

    it('drops whatever it cannot read, and is nothing when nothing is left', () => {
        expect(
            readTransactionLink('?from=yesterday&currency=eur&direction=SIDEWAYS&counterparty=%20%20&page=4'),
        ).toBeNull();
        expect(readTransactionLink(`?counterparty=${'x'.repeat(121)}`)).toBeNull();
        expect(readTransactionLink('?account=../admin&category=rent%3B')).toBeNull();
        expect(readTransactionLink('')).toBeNull();
    });

    it('is the plain list when it narrows by nothing', () => {
        expect(transactionsHref({})).toBe('/wallet/transactions');
    });
});

describe('monthDates', () => {
    it('spans the whole month, leap days included', () => {
        expect(monthDates('2026-03')).toEqual({ from: '2026-03-01', to: '2026-03-31' });
        expect(monthDates('2028-02')).toEqual({ from: '2028-02-01', to: '2028-02-29' });
        expect(monthDates('2026-04')).toEqual({ from: '2026-04-01', to: '2026-04-30' });
    });
});
