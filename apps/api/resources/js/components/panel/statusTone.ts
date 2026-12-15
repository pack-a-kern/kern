export type StatusTone = 'ok' | 'warn' | 'bad' | 'idle';

/** Each tone's dot colour — the `Status` dot's, and any other mark that says the same state (a run strip). */
export const STATUS_DOT: Record<StatusTone, string> = {
    ok: 'bg-emerald-500',
    warn: 'bg-amber-500',
    bad: 'bg-destructive',
    idle: 'bg-muted-foreground/50',
};

/**
 * A status tone as a text colour, for the dot-and-label form the document tables use.
 *
 * One copy, so the inbox and the review screen describe a document's state identically.
 */
export function statusToneClass(tone: StatusTone): string {
    return {
        ok: 'text-success',
        warn: 'text-warning',
        bad: 'text-destructive',
        idle: 'text-muted-foreground',
    }[tone];
}
