/**
 * The taxes, in the order a person meets them.
 *
 * Six rules produce six lines, but a taxpayer owes three taxes — and the same freelance income appears in three
 * of those lines, which is what made an earlier screen read as though it had been earned three times over. So
 * the bill is stated a tax at a time, and the lines are the parts.
 */
export const TAX_ORDER = ['INCOME_TAX', 'CAS', 'CASS'] as const;

/** What these helpers read of a line. */
export interface LineFigures {
    taxCode: string;
    taxMinor: number;
    /** What the rule summed before anything else; null when it summed nothing. */
    incomeMinor: number | null;
}

/**
 * Each tax the lines name, once, in {@link TAX_ORDER}, with the engine's own total for it.
 *
 * A tax this screen has not been taught about comes after the known ones, alphabetically, rather than being
 * dropped: a figure must never go missing because the screen did not expect it.
 */
export function taxesInOrder(
    lines: readonly { taxCode: string }[],
    totals: Readonly<Record<string, number>>,
): { taxCode: string; totalMinor: number }[] {
    const rank = (taxCode: string): number => {
        const known = TAX_ORDER.indexOf(taxCode as (typeof TAX_ORDER)[number]);

        return known === -1 ? TAX_ORDER.length : known;
    };

    return [...new Set(lines.map((line) => line.taxCode))]
        .sort((left, right) => rank(left) - rank(right) || left.localeCompare(right))
        .map((taxCode) => ({ taxCode, totalMinor: totals[taxCode] ?? 0 }));
}

/**
 * The lines worth a card — those that read some income or owe something — and the rest, which checked and
 * found nothing. Each keeps its order.
 */
export function splitByCounting<T extends LineFigures>(lines: readonly T[]): { counting: T[]; quiet: T[] } {
    const counting: T[] = [];
    const quiet: T[] = [];

    for (const line of lines) {
        (line.taxMinor !== 0 || (line.incomeMinor !== null && line.incomeMinor !== 0) ? counting : quiet).push(line);
    }

    return { counting, quiet };
}
