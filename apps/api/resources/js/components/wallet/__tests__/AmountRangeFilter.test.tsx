import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { ANY_AMOUNT } from '../../../lib/amountRange';
import type { AmountBucket } from '../../../types/wallet';
import AmountRangeFilter from '../AmountRangeFilter';

function openPicker(value = ANY_AMOUNT, currency = '', histogram: AmountBucket[] = []) {
    const onChange = vi.fn();
    const user = userEvent.setup();

    render(<AmountRangeFilter value={value} currency={currency} histogram={histogram} onChange={onChange} />);

    return { onChange, user, open: () => user.click(screen.getByRole('button', { name: /^Amount:/ })) };
}

describe('the amount picker', () => {
    // The slider measures its thumbs; jsdom has no layout, so there is nothing to observe.
    beforeEach(() => {
        vi.stubGlobal(
            'ResizeObserver',
            class {
                observe(): void {}
                unobserve(): void {}
                disconnect(): void {}
            },
        );
    });

    afterEach(() => {
        cleanup();
        vi.unstubAllGlobals();
    });

    it('takes the bars a pointer drags across, in either direction', async () => {
        const histogram: AmountBucket[] = [
            { from: 1_000, to: 2_000, count: 4 },
            { from: 2_000, to: 5_000, count: 1 },
            { from: 5_000, to: 10_000, count: 3 },
        ];
        const { onChange, user, open } = openPicker(ANY_AMOUNT, '', histogram);

        await open();

        // jsdom lays nothing out: give the row of bars a width, three bars of 100px each.
        const bars = document.querySelector<HTMLElement>('.amount-histogram');

        if (bars === null) {
            throw new Error('no bars drawn');
        }

        bars.getBoundingClientRect = () => DOMRect.fromRect({ x: 0, y: 0, width: 300, height: 72 });
        bars.setPointerCapture = vi.fn();

        // From the middle bar back to the first: the two of them, the smallest end left open.
        fireEvent.pointerDown(bars, { pointerId: 1, clientX: 150 });
        fireEvent.pointerMove(bars, { pointerId: 1, clientX: 40 });
        fireEvent.pointerUp(bars, { pointerId: 1, clientX: 40 });

        expect(screen.getByRole('textbox', { name: 'At least' })).toHaveProperty('value', '');
        expect(screen.getByRole('textbox', { name: 'At most' })).toHaveProperty('value', '50');

        await user.click(screen.getByRole('button', { name: 'Apply' }));

        expect(onChange).toHaveBeenCalledWith({ min: null, max: 5_000 });
    });

    it('applies a range of one’s own, and nothing while it is being typed', async () => {
        const { onChange, user, open } = openPicker();

        await open();
        await user.type(screen.getByRole('textbox', { name: 'At least' }), '12,5');
        await user.type(screen.getByRole('textbox', { name: 'At most' }), '40{Enter}');

        expect(onChange).toHaveBeenCalledTimes(1);
        expect(onChange).toHaveBeenCalledWith({ min: 1_250, max: 4_000 });
    });

    it('will not apply a range upside down, and says why', async () => {
        const { onChange, user, open } = openPicker();

        await open();
        await user.type(screen.getByRole('textbox', { name: 'At least' }), '500');
        await user.type(screen.getByRole('textbox', { name: 'At most' }), '100');

        expect(screen.getByRole('alert').textContent).toBe('The first amount is larger than the second');
        expect(screen.getByRole('button', { name: 'Apply' })).toHaveProperty('disabled', true);
        expect(onChange).not.toHaveBeenCalled();
    });

    it('opens onto the range in force, and clears it', async () => {
        const { onChange, user, open } = openPicker({ min: 1_250, max: null }, 'EUR');

        expect(screen.getByRole('button', { name: /^Amount:/ }).textContent).toContain('EUR');

        await open();

        expect(screen.getByRole('textbox', { name: 'At least' })).toHaveProperty('value', '12.5');

        await user.click(screen.getByRole('button', { name: 'Clear' }));

        expect(onChange).toHaveBeenCalledWith(ANY_AMOUNT);
    });

    it('draws the ledger’s amounts, and slides the boxes to a stop on them', async () => {
        const histogram: AmountBucket[] = [
            { from: 1_000, to: 2_000, count: 4 },
            { from: 2_000, to: 5_000, count: 1 },
            { from: 5_000, to: 10_000, count: 3 },
        ];
        const { user, open } = openPicker(ANY_AMOUNT, '', histogram);

        await open();

        const lower = screen.getByRole('slider', { name: 'At least' });

        expect(lower.getAttribute('aria-valuetext')).toBe('10');

        lower.focus();
        await user.keyboard('{ArrowRight}');

        expect(screen.getByRole('textbox', { name: 'At least' })).toHaveProperty('value', '20');
        expect(screen.getByRole('textbox', { name: 'At most' })).toHaveProperty('value', '');
    });
});
