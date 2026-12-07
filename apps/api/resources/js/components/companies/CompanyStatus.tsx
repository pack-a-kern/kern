import { CircleCheck, CircleHelp, OctagonX, TriangleAlert, type LucideIcon } from 'lucide-react';
import type { JSX } from 'react';

import { Pill } from '../panel';
import { useTranslation } from '../../i18n';

/** How a company's ONRC state reads at a glance: trading, on its way out, gone, or not known. */
const LOOKS: Record<string, { icon: LucideIcon; className: string } | undefined> = {
    active: { icon: CircleCheck, className: 'bg-success/10 text-success' },
    dissolving: { icon: TriangleAlert, className: 'bg-warning/15 text-warning' },
    suspended: { icon: TriangleAlert, className: 'bg-warning/15 text-warning' },
    insolvent: { icon: OctagonX, className: 'bg-destructive/10 text-destructive' },
    radiated: { icon: OctagonX, className: 'bg-destructive/10 text-destructive' },
};

const UNKNOWN = { icon: CircleHelp, className: '' };

/**
 * A company's state (`CompanyStatus`) as a badge: a mark, a colour and the word — the word carries it, the mark
 * and colour only help.
 */
export default function CompanyStatus({ status }: { status: string | null }): JSX.Element {
    const { t } = useTranslation();
    const key = status ?? 'unknown';
    const look = LOOKS[key] ?? UNKNOWN;

    return (
        <Pill className={look.className}>
            <look.icon aria-hidden="true" />
            {t((d) => d.companies.statuses[key] ?? key)}
        </Pill>
    );
}
