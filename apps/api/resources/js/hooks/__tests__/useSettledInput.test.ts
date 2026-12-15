import { renderHook } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { useSettledInput } from '../useSettledInput';

describe('useSettledInput', () => {
    beforeEach(() => {
        vi.useFakeTimers();
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('commits what was typed once the typing pauses, and only the last of it', () => {
        const commit = vi.fn();
        const { rerender } = renderHook(
            ({ typed }) => {
                useSettledInput(typed, '', commit);
            },
            { initialProps: { typed: '1' } },
        );

        vi.advanceTimersByTime(200);
        rerender({ typed: '12' });
        vi.advanceTimersByTime(200);

        expect(commit).not.toHaveBeenCalled();

        vi.advanceTimersByTime(100);

        expect(commit).toHaveBeenCalledTimes(1);
        expect(commit).toHaveBeenCalledWith('12');
    });

    it('commits nothing while the box already agrees with the filter — a value restored from memory stays', () => {
        const commit = vi.fn();

        renderHook(() => {
            useSettledInput('lukoil', 'lukoil', commit);
        });

        vi.advanceTimersByTime(1000);

        expect(commit).not.toHaveBeenCalled();
    });

    it('drops a pending commit once the filter catches up by another way, such as a chip cleared', () => {
        const commit = vi.fn();
        const { rerender } = renderHook(
            ({ typed, committed }) => {
                useSettledInput(typed, committed, commit);
            },
            { initialProps: { typed: 'abc', committed: '' } },
        );

        rerender({ typed: '', committed: '' });
        vi.advanceTimersByTime(1000);

        expect(commit).not.toHaveBeenCalled();
    });
});
