/**
 * A transaction's tags after a bulk change: those to remove taken off, those to add put on, each once.
 * Null where that is the set it already has, so a row the change does not touch is not written — no
 * request, and no line in its history saying it was changed to what it was.
 */
export function retagged(
    current: readonly string[],
    add: readonly string[],
    remove: readonly string[],
): string[] | null {
    const next = [...new Set([...current.filter((name) => !remove.includes(name)), ...add])];
    const same = next.length === current.length && next.every((name) => current.includes(name));

    return same ? null : next;
}
