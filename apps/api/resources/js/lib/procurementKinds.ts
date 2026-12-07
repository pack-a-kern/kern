import { FileSignature, ShoppingCart, type LucideIcon } from 'lucide-react';

/** The kinds of public procurement record, in the order a filter offers them. */
export const PROCUREMENT_KINDS = ['contract', 'direct_acquisition'] as const;

/**
 * How each kind is told apart at a glance: a mark and a colour of its own (`.tone-*` in `app.css`), always beside
 * its name — the same in the filter and in the table.
 */
export const PROCUREMENT_KIND_LOOK: Record<string, { icon: LucideIcon; tone: string } | undefined> = {
    contract: { icon: FileSignature, tone: 'tone-blue' },
    direct_acquisition: { icon: ShoppingCart, tone: 'tone-teal' },
};
