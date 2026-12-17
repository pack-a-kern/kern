import { describe, expect, it } from 'vitest';
import { groupIncomeSources, parseIncomeSources, type IncomeSource } from '../incomeSources';

describe('parseIncomeSources', () => {
    it('reads each kind, payer and account with its payments and RON', () => {
        const answer = parseIncomeSources({
            sources: [
                {
                    category_code: 'DIVIDENDS',
                    payer: 'Exemplu SA',
                    instrument: 'Exemplu SA (EXMPL)',
                    account_id: '01a00000-0000-7000-8000-000000000001',
                    account_name: 'Broker',
                    account_kind: 'BROKER',
                    count: 4,
                    ron_minor: 4_120_000,
                },
            ],
        });

        expect(answer).toEqual({
            sources: [
                {
                    categoryCode: 'DIVIDENDS',
                    payer: 'Exemplu SA',
                    instrument: 'Exemplu SA (EXMPL)',
                    accountId: '01a00000-0000-7000-8000-000000000001',
                    accountName: 'Broker',
                    accountKind: 'BROKER',
                    count: 4,
                    ronMinor: 4_120_000,
                },
            ],
        });
    });

    it('marks an amount whose transaction is gone, rather than naming an account it no longer has', () => {
        const answer = parseIncomeSources({
            sources: [
                {
                    category_code: 'INTEREST',
                    payer: null,
                    account_id: null,
                    account_name: null,
                    count: 1,
                    ron_minor: 500,
                },
            ],
        });

        expect(answer?.sources[0]?.accountName).toBeNull();
        expect(answer?.sources[0]?.payer).toBeNull();
    });

    it('answers null for a line computed before lines recorded what they counted', () => {
        expect(parseIncomeSources({ sources: null })).toBeNull();
    });
});

describe('groupIncomeSources', () => {
    const source = (categoryCode: string, payer: string, ronMinor: number): IncomeSource => ({
        categoryCode,
        payer,
        instrument: null,
        accountId: null,
        accountName: '',
        accountKind: 'GENERAL',
        count: 1,
        ronMinor,
    });

    it('puts payers under their kind, the largest kind first, keeping the payers in order', () => {
        const groups = groupIncomeSources([
            source('DIVIDENDS', 'Exemplu A', 2_000),
            source('DIVIDENDS', 'Exemplu B', 500),
            source('RENT', 'Exemplu C', 3_000),
        ]);

        expect(groups.map((group) => [group.categoryCode, group.ronMinor])).toEqual([
            ['RENT', 3_000],
            ['DIVIDENDS', 2_500],
        ]);
        expect(groups[1]?.sources.map((row) => row.payer)).toEqual(['Exemplu A', 'Exemplu B']);
    });

    it('answers nothing for nothing', () => {
        expect(groupIncomeSources([])).toEqual([]);
    });
});
