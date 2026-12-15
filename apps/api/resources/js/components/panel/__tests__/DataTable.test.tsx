import { cleanup, render } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import { DataTable } from '../index';

describe('a table whose rows are being replaced', () => {
    afterEach(() => {
        cleanup();
    });

    it('keeps its rows, marked busy, instead of swapping them out', () => {
        const { container, getByText } = render(
            <DataTable busy head={<th>Payee</th>}>
                <tr>
                    <td>Last page’s row</td>
                </tr>
            </DataTable>,
        );

        expect(getByText('Last page’s row')).toBeTruthy();
        expect(container.querySelector('.table-wrap')?.getAttribute('aria-busy')).toBe('true');
        expect(container.querySelector('table')?.classList.contains('data-table-busy')).toBe(true);
    });

    it('says nothing of the kind once they have arrived', () => {
        const { container } = render(
            <DataTable head={<th>Payee</th>}>
                <tr>
                    <td>Row</td>
                </tr>
            </DataTable>,
        );

        expect(container.querySelector('.table-wrap')?.hasAttribute('aria-busy')).toBe(false);
        expect(container.querySelector('table')?.classList.contains('data-table-busy')).toBe(false);
    });
});
