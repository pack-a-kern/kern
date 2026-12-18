import { describe, expect, it } from 'vitest';

import { parseStatementImportDetail } from './statementImport';

/**
 * The mapping a person confirmed, read back.
 *
 * Every field of the form has travelled the same road three times — validated on the way in, stored,
 * and parsed on the way out — and a key missing from any one of the three is a choice that looks
 * like it was never made. The reference's second place was dropped twice that way, once by the
 * request validator and once here, so it is the one asserted.
 */
describe('parseStatementImportDetail', () => {
    const body = (mapping: unknown): string =>
        JSON.stringify({
            import: { id: 'imp-1', account_id: 'acc-1', status: 'MAPPING', created_at: '2026-03-05T10:00:00+00:00' },
            preview: {},
            mapping,
            proposals: { ai: 0, rule: 0 },
            rows: [],
            total: 0,
            page: 1,
            per_page: 25,
            categories: [],
        });

    const form = {
        layout: 'row',
        date: { type: 'index', value: 0, format: 'DD.MM.YYYY' },
        amounts: {
            mode: 'signed',
            amount: { type: 'index', value: 2 },
            decimal_separator: ',',
            thousands_separator: '.',
        },
        counterparty: { debit: { type: 'index', value: 4 }, credit: null },
        reference: {
            // One place stays an object, several become a list: both shapes are read back.
            debit: [
                { type: 'index', value: 4 },
                { type: 'index', value: 5 },
            ],
            credit: { type: 'label', value: 'Numar autorizare' },
        },
    };

    it('keeps every place of a field, in the order they are tried', () => {
        const parsed = parseStatementImportDetail(JSON.parse(body(form)));

        expect(parsed.mapping?.reference.debit).toEqual([
            { type: 'index', value: 4 },
            { type: 'index', value: 5 },
        ]);
        expect(parsed.mapping?.reference.credit).toEqual([{ type: 'label', value: 'Numar autorizare' }]);
    });

    it('reads a field that names nowhere as no places at all', () => {
        const parsed = parseStatementImportDetail(
            JSON.parse(body({ ...form, reference: { debit: { type: 'index', value: 4 }, credit: null } })),
        );

        expect(parsed.mapping?.reference.debit).toEqual([{ type: 'index', value: 4 }]);
        expect(parsed.mapping?.reference.credit).toEqual([]);
    });

    it('keeps the own-money choice a known layout comes with, and whether it is imported', () => {
        const ownMoney = { lines: ['Example top-up'], category: 'TRANSFER', imported: false };
        const parsed = parseStatementImportDetail(JSON.parse(body({ ...form, own_money: ownMoney })));

        expect(parsed.mapping?.own_money).toEqual(ownMoney);
        expect(parseStatementImportDetail(JSON.parse(body(form))).mapping?.own_money).toBeNull();
    });

    it('keeps where a payee name ends and the bank’s own charges, so a confirmed form loses neither', () => {
        const parsed = parseStatementImportDetail(
            JSON.parse(body({ ...form, counterparty_ends_at: ',', bank_lines: ['Example fee'] })),
        );
        const plain = parseStatementImportDetail(JSON.parse(body(form))).mapping;

        expect(parsed.mapping?.counterparty_ends_at).toBe(',');
        expect(parsed.mapping?.bank_lines).toEqual(['Example fee']);
        expect([plain?.counterparty_ends_at, plain?.bank_lines]).toEqual([null, []]);
    });

    it('reads a currency taken from a column, not only a fixed code', () => {
        const parsed = parseStatementImportDetail(JSON.parse(body({ ...form, currency: { type: 'index', value: 5 } })));

        expect(parsed.mapping?.currency).toEqual({ type: 'index', value: 5 });
    });

    it('reads the known layout and a bank found by it, and nothing it does not know', () => {
        const read = (preview: unknown) => parseStatementImportDetail({ ...JSON.parse(body(form)), preview }).preview;

        expect(read({ layout: 'example', bank_source: 'LAYOUT' })).toMatchObject({
            layout: 'example',
            bankSource: 'LAYOUT',
        });
        expect(read({ bank_source: 'ELSEWHERE' })).toMatchObject({ layout: null, bankSource: null });
    });
});
