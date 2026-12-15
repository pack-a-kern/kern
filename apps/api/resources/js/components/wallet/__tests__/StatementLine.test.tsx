import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it } from 'vitest';
import type { SourceLine } from '../../../types/wallet';
import StatementLine from '../StatementLine';

const line: SourceLine = {
    importId: 'imp-1',
    fileName: 'extras.csv',
    documentId: 'doc-1',
    rowNumber: 14,
    description: 'POS 1234 SHOP',
    counterparty: 'SHOP SRL',
    reference: 'REF-9',
    fields: [
        { name: 'Data', value: '05.03.2026' },
        { name: 'Detalii', value: 'POS 1234 SHOP' },
    ],
};

describe('a transaction’s statement line', () => {
    afterEach(() => {
        cleanup();
    });

    it('opens onto the bank’s own fields, under the file’s own names, with the way to the file', async () => {
        const user = userEvent.setup();
        render(<StatementLine line={line} />);

        await user.click(screen.getByRole('button', { name: 'Statement · row 14' }));

        expect(screen.getByText('extras.csv · row 14')).toBeTruthy();
        expect(screen.getByText('Detalii')).toBeTruthy();
        expect(screen.getByText('05.03.2026')).toBeTruthy();
        expect(screen.getByRole('link', { name: 'Open the statement' }).getAttribute('href')).toBe(
            '/documents/doc-1/review',
        );
    });

    it('falls back to what the import read out, for a line imported before the fields were kept', async () => {
        const user = userEvent.setup();
        render(<StatementLine line={{ ...line, fields: [], reference: null, documentId: null }} />);

        await user.click(screen.getByRole('button', { name: 'Statement · row 14' }));

        expect(screen.getByText('POS 1234 SHOP')).toBeTruthy();
        expect(screen.getByText('SHOP SRL')).toBeTruthy();
        expect(screen.queryByText('Reference')).toBeNull();
        expect(screen.queryByRole('link')).toBeNull();
    });
});
