/**
 * A delimited text file read for showing, not for importing: the bank's statement as a table on its
 * document's page. The import has a reader of its own, server-side, which decides what each cell means;
 * this one only cuts lines into cells, so a person can see what the bank sent.
 */

/** The separators a statement uses, the likeliest first. */
const SEPARATORS = [';', ',', '\t'] as const;

/**
 * The text of a file's bytes: UTF-8 when they are, else Windows-1250 — what a Romanian bank's older
 * exports are written in, and what turned "ș" into "Èo" when read as UTF-8.
 */
export function decodeText(bytes: ArrayBuffer): string {
    try {
        return new TextDecoder('utf-8', { fatal: true }).decode(bytes).replace(/^\uFEFF/u, '');
    } catch {
        return new TextDecoder('windows-1250').decode(bytes);
    }
}

/**
 * The separator the first lines use most and alike: the one that splits most of them into the same
 * number of cells, more than one. Null when none does — the text is not a table.
 */
export function separatorOf(text: string): string | null {
    // The opening lines are enough, and only they are split.
    const lines = text
        .slice(0, 16 * 1024)
        .split(/\r?\n/u)
        .filter((line) => line.trim() !== '')
        .slice(0, 20);
    let best: { separator: string; score: number } | null = null;

    for (const separator of SEPARATORS) {
        const counts = lines.map((line) => splitLine(line, separator).length);
        const common = mostCommon(counts);

        if (common < 2) {
            continue;
        }

        const score = counts.filter((count) => count === common).length * common;

        if (best === null || score > best.score) {
            best = { separator, score };
        }
    }

    return best?.separator ?? null;
}

/**
 * The rows of a delimited text, each a list of cells: quotes kept together across separators and line
 * breaks, a doubled quote read as one. At most `limit` rows — a statement can run to thousands, and the
 * page shows a look, not the file.
 */
export function parseRows(text: string, separator: string, limit: number): { rows: string[][]; truncated: boolean } {
    const rows: string[][] = [];
    let row: string[] = [];
    let cell = '';
    let quoted = false;

    for (let index = 0; index < text.length; index++) {
        const char = text.charAt(index);

        if (quoted) {
            if (char === '"' && text.charAt(index + 1) === '"') {
                cell += '"';
                index++;
            } else if (char === '"') {
                quoted = false;
            } else {
                cell += char;
            }

            continue;
        }

        if (char === '"' && cell === '') {
            quoted = true;
        } else if (char === separator) {
            row.push(cell);
            cell = '';
        } else if (char === '\n' || char === '\r') {
            if (char === '\r' && text.charAt(index + 1) === '\n') {
                index++;
            }

            row.push(cell);
            cell = '';

            if (row.some((value) => value.trim() !== '')) {
                if (rows.length === limit) {
                    return { rows, truncated: true };
                }

                rows.push(row);
            }

            row = [];
        } else {
            cell += char;
        }
    }

    row.push(cell);

    if (row.some((value) => value.trim() !== '')) {
        if (rows.length === limit) {
            return { rows, truncated: true };
        }

        rows.push(row);
    }

    return { rows, truncated: false };
}

function splitLine(line: string, separator: string): string[] {
    return parseRows(line, separator, 1).rows[0] ?? [];
}

function mostCommon(values: number[]): number {
    const tally = new Map<number, number>();

    for (const value of values) {
        tally.set(value, (tally.get(value) ?? 0) + 1);
    }

    let best = 0;
    let seen = 0;

    for (const [value, times] of tally) {
        if (times > seen || (times === seen && value > best)) {
            best = value;
            seen = times;
        }
    }

    return best;
}
