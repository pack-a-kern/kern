import { describe, expect, it } from 'vitest';
import { isMovable, moveSourceOf } from '../moveMoney';
import type { TransactionSummary } from '../../types/wallet';

function row(overrides: Partial<TransactionSummary>): TransactionSummary {
    return {
        id: 'tx-1',
        accountId: 'broker-ron',
        accountName: '',
        accountKind: 'INVESTMENTS',
        accountHeldAt: 'BROKER',
        movedWithAccountId: null,
        movedBy: null,
        bookedAt: '2026-03-01',
        amountMinor: 8_400,
        currencyCode: 'RON',
        description: 'Exemplu SA',
        counterparty: null,
        classificationStatus: 'CLASSIFIED',
        splits: [],
        source: 'SYSTEM',
        documentId: null,
        bankId: null,
        bankName: null,
        tags: [],
        importId: null,
        sourceLine: null,
        ...overrides,
    };
}

describe('what can be moved', () => {
    it('is money that came into an investments account and was not itself moved', () => {
        expect(isMovable(row({}))).toBe(true);
        // Money that left — a move out, or anything else going out — is not moved on again.
        expect(isMovable(row({ amountMinor: -8_400 }))).toBe(false);
        expect(isMovable(row({ accountKind: 'GENERAL' }))).toBe(false);
        expect(isMovable(row({ movedWithAccountId: 'general' }))).toBe(false);
        // A payout moved on already is not moved a second time.
        expect(
            isMovable(row({ movedBy: { transactionId: 'out', accountId: 'general', bookedAt: '2026-04-01' } })),
        ).toBe(false);
    });

    it('moves ticked rows of one investments account as one sum', () => {
        expect(moveSourceOf([row({ id: 'a' }), row({ id: 'b', amountMinor: 1_600 })])).toEqual({
            accountId: 'broker-ron',
            currencyCode: 'RON',
            totalMinor: 10_000,
            transactionIds: ['a', 'b'],
        });
    });

    it('moves nothing from rows of two accounts, from a row that cannot be moved, or from none', () => {
        expect(moveSourceOf([row({}), row({ id: 'b', accountId: 'broker-eur', currencyCode: 'EUR' })])).toBeNull();
        expect(moveSourceOf([row({}), row({ id: 'b', accountKind: 'GENERAL', source: 'MANUAL' })])).toBeNull();
        expect(moveSourceOf([])).toBeNull();
    });
});
