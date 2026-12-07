import { Ban, Bot, CircleCheck, Star, Tags } from 'lucide-react';
import type { JSX } from 'react';

import { useTranslation } from '../../i18n';
import { cn } from '../../lib/utils';
import { Pill } from '../panel';

/**
 * The marks the API access screens put on an account and a plan, the same on the list and on the account's own
 * page: its plan in blue, its kind in violet, whether it may read — green, or red once blocked — and the default
 * plan's star. Each carries its word beside its colour, so the colour is never the only thing that says it.
 */
export function PlanPill({ name }: { name: string }): JSX.Element {
    return (
        <Pill className={cn('tone', 'tone-blue')}>
            <Tags aria-hidden="true" />
            {name}
        </Pill>
    );
}

export function DefaultPlanPill(): JSX.Element {
    const { t } = useTranslation();

    return (
        <Pill tone="locked">
            <Star aria-hidden="true" />
            {t((d) => d.pages.companiesAccess.default)}
        </Pill>
    );
}

export function AccountStatePill({ blocked }: { blocked: boolean }): JSX.Element {
    const { t } = useTranslation();

    return blocked ? (
        <Pill className="bg-destructive/10 text-destructive">
            <Ban aria-hidden="true" />
            {t((d) => d.pages.companiesAccess.blocked)}
        </Pill>
    ) : (
        <Pill className="bg-success/10 text-success">
            <CircleCheck aria-hidden="true" />
            {t((d) => d.pages.companiesAccount.active)}
        </Pill>
    );
}

export function AccountKindPill({ kind }: { kind: string }): JSX.Element {
    const { t } = useTranslation();

    return (
        <Pill className={cn('tone', 'tone-violet')}>
            <Bot aria-hidden="true" />
            {t((d) => d.pages.companiesAccount.kinds[kind] ?? kind)}
        </Pill>
    );
}
