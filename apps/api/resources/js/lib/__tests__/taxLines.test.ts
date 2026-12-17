import { describe, expect, it } from 'vitest';
import { splitByCounting, taxesInOrder } from '../taxLines';

describe('taxesInOrder', () => {
    it('names each tax once, in the order a person meets them, with its total', () => {
        const taxes = taxesInOrder(
            [{ taxCode: 'CASS' }, { taxCode: 'INCOME_TAX' }, { taxCode: 'CASS' }, { taxCode: 'CAS' }],
            { INCOME_TAX: 144_000, CASS: 259_500 },
        );

        expect(taxes).toEqual([
            { taxCode: 'INCOME_TAX', totalMinor: 144_000 },
            { taxCode: 'CAS', totalMinor: 0 },
            { taxCode: 'CASS', totalMinor: 259_500 },
        ]);
    });

    it('keeps a tax it was not taught about, after the known ones, alphabetically', () => {
        const taxes = taxesInOrder([{ taxCode: 'ZETA' }, { taxCode: 'ALPHA' }, { taxCode: 'CAS' }], {});

        expect(taxes.map((tax) => tax.taxCode)).toEqual(['CAS', 'ALPHA', 'ZETA']);
    });
});

describe('splitByCounting', () => {
    const line = (taxCode: string, taxMinor: number, incomeMinor: number | null) => ({
        taxCode,
        taxMinor,
        incomeMinor,
    });

    it('gives a card to a line with income or a figure owed, and folds the rest, each in order', () => {
        const owes = line('INCOME_TAX', 144_000, 1_800_000);
        const below = line('CASS', 0, 8_845);
        const nothing = line('CAS', 0, 0);
        const unread = line('INCOME_TAX', 0, null);

        expect(splitByCounting([nothing, owes, unread, below])).toEqual({
            counting: [owes, below],
            quiet: [nothing, unread],
        });
    });
});
