import { useEffect, useRef } from 'react';

/**
 * Hands what is being typed to `commit` once the typing pauses, rather than on every keystroke.
 *
 * For a filter whose box runs ahead of the value it filters by: the box shows each letter at once,
 * the filter follows a moment later, so typing a word costs one request instead of one per letter.
 * Nothing is committed while the two already agree — which is also what keeps a value restored
 * from memory from being overwritten by a box that starts out agreeing with it.
 *
 * `commit` is held in a ref, so a caller may pass an inline function without restarting the timer
 * on every render.
 */
export function useSettledInput(
    typed: string,
    committed: string,
    commit: (value: string) => void,
    delayMs = 300,
): void {
    const commitRef = useRef(commit);

    // Assigned in an effect rather than during render: a ref write during render is a side effect in
    // what must be a pure function.
    useEffect(() => {
        commitRef.current = commit;
    }, [commit]);

    useEffect(() => {
        if (typed === committed) {
            return;
        }

        const timer = window.setTimeout(() => {
            commitRef.current(typed);
        }, delayMs);

        return () => {
            window.clearTimeout(timer);
        };
    }, [typed, committed, delayMs]);
}
