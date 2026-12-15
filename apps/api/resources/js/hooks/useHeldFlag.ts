import { useEffect, useState } from 'react';

/**
 * A flag that, once raised, reads as raised for at least `minMs` — however soon it drops again.
 *
 * For a loading cue on something that is usually quick: shown only while the work lasts, a fast
 * answer turns it into a flicker too brief to read as anything, or leaves no sign at all that
 * something was done. Held a moment, it reads as a deliberate step — the click was taken, here is
 * the result. A flag that stays up longer than `minMs` is followed as it is.
 */
export function useHeldFlag(flag: boolean, minMs: number): boolean {
    const [previous, setPrevious] = useState(flag);
    const [held, setHeld] = useState(flag);

    // Adjusted during render rather than in an effect, so the cue is up in the very frame the flag
    // rises instead of one render behind it.
    if (flag !== previous) {
        setPrevious(flag);

        if (flag) {
            setHeld(true);
        }
    }

    useEffect(() => {
        if (!held) {
            return;
        }

        const timer = window.setTimeout(() => {
            setHeld(false);
        }, minMs);

        return () => {
            window.clearTimeout(timer);
        };
    }, [held, minMs]);

    return flag || held;
}
