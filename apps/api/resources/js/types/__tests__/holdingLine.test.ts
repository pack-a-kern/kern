import { describe, expect, it } from 'vitest';

import { parseHoldingLine } from '../investments';

const purchase = {
    id: '01900000-0000-7000-8000-000000000010',
    accountId: '01900000-0000-7000-8000-000000000011',
    instrumentId: '01900000-0000-7000-8000-000000000012',
    instrumentName: 'Exemplu SA',
    instrumentKind: 'SHARE',
    programme: null,
    symbol: 'EXMPL',
    isin: 'ROEXMPL00001',
    issueCode: null,
    currency: 'RON',
    heldAt: 'BROKER',
    units: '10',
    pricePerUnit: '100',
    boughtOn: '2026-02-01',
    feesMinor: 500,
    costMinor: 100_500,
    soldOn: null,
    proceedsMinor: null,
    resultMinor: null,
    saleTaxWithheldMinor: null,
    valueMinor: 120_000,
    valuationBasis: 'MARKET_PRICE',
    valuedOn: '2026-11-06',
};

describe('parseHoldingLine', () => {
    it('reads a purchase free to edit as unlocked', () => {
        expect(parseHoldingLine({ ...purchase, lockedBy: null }).lockedBy).toBeNull();
    });

    it('keeps the reason the server gives a purchase that can no longer be edited', () => {
        expect(parseHoldingLine({ ...purchase, lockedBy: 'LOT_CREDITED' }).lockedBy).toBe('LOT_CREDITED');
    });

    it('reads a server that sends no reason at all as unlocked, rather than failing the page', () => {
        expect(parseHoldingLine(purchase).lockedBy).toBeNull();
    });
});
