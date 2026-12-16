import { describe, expect, it } from 'vitest';
import { parseTransactions, typedMinor } from '../wallet';

describe('typedMinor', () => {
    it('reads a typed amount as minor units, with a point or a comma', () => {
        expect(typedMinor('100')).toBe(10_000);
        expect(typedMinor('12.5')).toBe(1_250);
        expect(typedMinor(' 0,07 ')).toBe(7);
        expect(typedMinor('0')).toBe(0);
        expect(typedMinor('0,5')).toBe(50);
    });

    it('reads nothing from what is not yet an amount, rather than guessing at it', () => {
        for (const typed of ['', '12,', '.5', '-5', '1.234', '1e3', 'abc', '1 000']) {
            expect(typedMinor(typed)).toBeNull();
        }
    });

    it('reads nothing past what a number can hold exactly', () => {
        expect(typedMinor('99999999999999999999')).toBeNull();
    });
});

describe('parseTransactions', () => {
    it('keeps the currencies the filter may offer, and nothing else the list holds', () => {
        expect(parseTransactions({ currencies_in_use: ['RON', 7, null, 'EUR'] }).currenciesInUse).toEqual([
            'RON',
            'EUR',
        ]);
        expect(parseTransactions({}).currenciesInUse).toEqual([]);
    });
});

describe('a row’s statement line', () => {
    const row = (fields: unknown) =>
        parseTransactions({
            transactions: [{ id: 't', source_line: { import_id: 'i', row_number: 3, fields } }],
        }).transactions[0]?.sourceLine;

    it('keeps the bank’s fields in the file’s order, and only those that are text', () => {
        expect(row({ Data: '05.03.2026', Suma: '-12,00', Bad: 7 })?.fields).toEqual([
            { name: 'Data', value: '05.03.2026' },
            { name: 'Suma', value: '-12,00' },
        ]);
    });

    it('reads no fields from a line that kept none', () => {
        expect(row([])?.fields).toEqual([]);
    });
});

describe('the amount histogram', () => {
    it('keeps the buckets it can read, and nothing else', () => {
        expect(
            parseTransactions({
                amount_histogram: [
                    { from: 1_000, to: 2_000, count: 3 },
                    { from: '2000', to: 5_000, count: 1 },
                    null,
                    { from: 5_000, to: 10_000, count: 1.5 },
                ],
            }).amountHistogram,
        ).toEqual([{ from: 1_000, to: 2_000, count: 3 }]);
    });
});

describe('a moved transaction', () => {
    it('names the account of its other half, and nothing for any other row', () => {
        const rows = parseTransactions({
            transactions: [
                { id: 'out', moved_with_account_id: 'general' },
                { id: 'plain', moved_with_account_id: null },
                { id: 'old' },
            ],
        }).transactions;

        expect(rows.map((row) => row.movedWithAccountId)).toEqual(['general', null, null]);
    });
});
