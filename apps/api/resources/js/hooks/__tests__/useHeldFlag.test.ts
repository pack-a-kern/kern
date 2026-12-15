import { act, renderHook } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { useHeldFlag } from '../useHeldFlag';

describe('useHeldFlag', () => {
    beforeEach(() => {
        vi.useFakeTimers();
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('stays down while the flag does', () => {
        const { result } = renderHook(() => useHeldFlag(false, 400));

        expect(result.current).toBe(false);
    });

    it('rises with the flag at once, and holds a quick one for the minimum', () => {
        const { result, rerender } = renderHook(({ flag }) => useHeldFlag(flag, 400), {
            initialProps: { flag: false },
        });

        rerender({ flag: true });
        expect(result.current).toBe(true);

        rerender({ flag: false });
        expect(result.current).toBe(true);

        act(() => {
            vi.advanceTimersByTime(399);
        });
        expect(result.current).toBe(true);

        act(() => {
            vi.advanceTimersByTime(1);
        });
        expect(result.current).toBe(false);
    });

    it('follows a flag that outlasts the minimum, and drops with it', () => {
        const { result, rerender } = renderHook(({ flag }) => useHeldFlag(flag, 400), {
            initialProps: { flag: false },
        });

        rerender({ flag: true });
        act(() => {
            vi.advanceTimersByTime(1_000);
        });
        expect(result.current).toBe(true);

        rerender({ flag: false });
        expect(result.current).toBe(false);
    });
});
