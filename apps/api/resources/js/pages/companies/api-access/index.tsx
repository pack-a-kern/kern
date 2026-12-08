import { Link, router } from '@inertiajs/react';
import { apiAccountHref } from '../../../lib/apiAccessLinks';
import {
    Activity,
    CalendarClock,
    CalendarDays,
    Gauge,
    KeyRound,
    Pencil,
    Plus,
    Star,
    Tags,
    Trash2,
    Banknote,
    Users,
} from 'lucide-react';
import { useCallback, useEffect, useRef, useState, type JSX } from 'react';
import { toast } from 'sonner';

import { deletePlan, getAccessOverview, makeDefaultPlan } from '../../../api/companiesApi';
import { AccountStatePill, DefaultPlanPill, PlanPill } from '../../../components/companies/AccessBadges';
import AccountDialog from '../../../components/companies/AccountDialog';
import PlanDialog from '../../../components/companies/PlanDialog';
import ConfirmDialog from '../../../components/ConfirmDialog';
import ErrorText from '../../../components/ErrorText';
import {
    ActionGroup,
    CellLabel,
    DataTable,
    EmptyState,
    Page,
    Panel,
    PanelButton,
    TableSkeleton,
} from '../../../components/panel';
import { useTranslation } from '../../../i18n';
import { describeApiFailure } from '../../../lib/apiErrors';
import { formatMinor, formatNumber } from '../../../lib/format';
import type { AccessOverview, AccessPlan } from '../../../types/companiesAccess';

/**
 * Who reads the company register through its API (ADR 0033 §6): the accounts that hold keys, with what each used
 * today and lately, and the plans whose limits they are held to. An account opens on its own page, where its keys
 * are made and revoked. Every change asks for the password or code again and is written to the audit trail.
 */
export default function CompaniesAccess(): JSX.Element {
    const { t, locale } = useTranslation();
    const [overview, setOverview] = useState<AccessOverview | null>(null);
    const [failure, setFailure] = useState<string | null>(null);
    // undefined: closed; null: a new one; a plan: that plan.
    const [editingPlan, setEditingPlan] = useState<AccessPlan | null | undefined>(undefined);
    const [newAccount, setNewAccount] = useState(false);
    const [deleting, setDeleting] = useState<AccessPlan | null>(null);

    // Bumped after a change, to read the overview again.
    const [version, setVersion] = useState(0);
    const load = useCallback((): void => {
        setVersion((current) => current + 1);
    }, []);

    useEffect(() => {
        let active = true;

        getAccessOverview().then(
            (loaded) => {
                if (active) {
                    setOverview(loaded);
                    setFailure(null);
                }
            },
            (cause: unknown) => {
                if (!active) {
                    return;
                }
                setFailure(describeApiFailure(cause, t));
            },
        );

        return () => {
            active = false;
        };
    }, [version, t]);

    const keyLimits = new Map(overview?.plans.map((plan) => [plan.id, plan.keysPerAccount]) ?? []);
    const windowLabel = t((d) => d.pages.companiesAccess.columns.window).replace(
        '{days}',
        String(overview?.usageDays ?? ''),
    );
    const limit = (value: number | null): string =>
        value === null ? t((d) => d.pages.companiesAccess.unlimited) : formatNumber(value, locale);

    // One change at a time: a second click while the first is on its way is ignored.
    const changing = useRef(false);
    const makeDefault = (plan: AccessPlan): void => {
        if (changing.current) {
            return;
        }
        changing.current = true;

        makeDefaultPlan(plan.id)
            .then(
                () => {
                    toast.success(t((d) => d.pages.companiesAccess.defaultChanged).replace('{name}', plan.name));
                    load();
                },
                (cause: unknown) => {
                    toast.error(describeApiFailure(cause, t));
                },
            )
            .finally(() => {
                changing.current = false;
            });
    };

    if (failure !== null && overview === null) {
        return (
            <Page title={t((d) => d.pages.companiesAccess.title)}>
                <EmptyState icon={<KeyRound className="size-5" />} title={failure} />
            </Page>
        );
    }

    return (
        <Page title={t((d) => d.pages.companiesAccess.title)} lede={t((d) => d.pages.companiesAccess.description)}>
            {/* A reload that failed over figures already shown: they stay, marked as not refreshed. */}
            <ErrorText message={failure} />
            <Panel
                title={t((d) => d.pages.companiesAccess.accountsTitle)}
                description={t((d) => d.pages.companiesAccess.accountsDescription)}
                icon={<KeyRound className="size-4" />}
                flush
                aside={
                    <PanelButton
                        aria-label={t((d) => d.pages.companiesAccess.accountNew)}
                        primary
                        disabled={overview === null}
                        onClick={() => {
                            setNewAccount(true);
                        }}
                    >
                        <Plus className="size-3.5" aria-hidden="true" />
                        <span className="hidden sm:inline">{t((d) => d.pages.companiesAccess.accountNew)}</span>
                    </PanelButton>
                }
            >
                {overview === null ? (
                    <TableSkeleton />
                ) : overview.accounts.length === 0 ? (
                    <EmptyState
                        icon={<KeyRound className="size-5" />}
                        title={t((d) => d.pages.companiesAccess.accountsNone)}
                        description={t((d) => d.pages.companiesAccess.accountsNoneHint)}
                    />
                ) : (
                    <DataTable
                        stacked
                        head={
                            <>
                                <th>{t((d) => d.pages.companiesAccess.columns.account)}</th>
                                <th>{t((d) => d.pages.companiesAccess.columns.plan)}</th>
                                <th className="col-figure">{t((d) => d.pages.companiesAccess.columns.keys)}</th>
                                <th className="col-figure">{t((d) => d.pages.companiesAccess.columns.today)}</th>
                                <th className="col-figure">{windowLabel}</th>
                            </>
                        }
                    >
                        {overview.accounts.map((account) => {
                            const keyLimit = keyLimits.get(account.plan.id) ?? null;

                            return (
                                <tr key={account.id}>
                                    <td className="col-primary">
                                        <Link
                                            href={apiAccountHref(account.id)}
                                            className="font-semibold hover:underline"
                                        >
                                            {account.name}
                                        </Link>
                                        <span className="mt-1 flex flex-wrap gap-1.5">
                                            <AccountStatePill blocked={account.blockedAt !== null} />
                                        </span>
                                    </td>
                                    <td>
                                        <CellLabel icon={<Tags className="size-3.5" aria-hidden="true" />}>
                                            {t((d) => d.pages.companiesAccess.columns.plan)}
                                        </CellLabel>
                                        <PlanPill name={account.plan.name} />
                                    </td>
                                    <td className="col-figure">
                                        <CellLabel icon={<KeyRound className="size-3.5" aria-hidden="true" />}>
                                            {t((d) => d.pages.companiesAccess.columns.keys)}
                                        </CellLabel>
                                        {keyLimit === null
                                            ? formatNumber(account.keys, locale)
                                            : `${formatNumber(account.keys, locale)} / ${formatNumber(keyLimit, locale)}`}
                                    </td>
                                    <td className="col-figure">
                                        <CellLabel icon={<Activity className="size-3.5" aria-hidden="true" />}>
                                            {t((d) => d.pages.companiesAccess.columns.today)}
                                        </CellLabel>
                                        {formatNumber(account.requestsToday, locale)}
                                    </td>
                                    <td className="col-figure">
                                        <CellLabel icon={<CalendarClock className="size-3.5" aria-hidden="true" />}>
                                            {windowLabel}
                                        </CellLabel>
                                        {formatNumber(account.requestsWindow, locale)}
                                    </td>
                                </tr>
                            );
                        })}
                    </DataTable>
                )}
            </Panel>

            <Panel
                title={t((d) => d.pages.companiesAccess.plansTitle)}
                description={t((d) => d.pages.companiesAccess.plansDescription)}
                icon={<Tags className="size-4" />}
                flush
                aside={
                    <PanelButton
                        aria-label={t((d) => d.pages.companiesAccess.planNew)}
                        primary
                        disabled={overview === null}
                        onClick={() => {
                            setEditingPlan(null);
                        }}
                    >
                        <Plus className="size-3.5" aria-hidden="true" />
                        <span className="hidden sm:inline">{t((d) => d.pages.companiesAccess.planNew)}</span>
                    </PanelButton>
                }
            >
                {overview === null ? (
                    <TableSkeleton />
                ) : (
                    <DataTable
                        stacked
                        head={
                            <>
                                <th>{t((d) => d.pages.companiesAccess.columns.plan)}</th>
                                <th className="col-figure">{t((d) => d.pages.companiesAccess.perMinute)}</th>
                                <th className="col-figure">{t((d) => d.pages.companiesAccess.perDay)}</th>
                                <th className="col-figure">{t((d) => d.pages.companiesAccess.keysPerAccount)}</th>
                                <th className="col-figure">{t((d) => d.pages.companiesAccess.price)}</th>
                                <th className="col-figure">{t((d) => d.pages.companiesAccess.columns.accounts)}</th>
                                <th
                                    className="col-end"
                                    aria-label={t((d) => d.pages.companiesAccess.columns.actions)}
                                />
                            </>
                        }
                    >
                        {overview.plans.map((plan) => (
                            <tr key={plan.id}>
                                <td className="col-primary">
                                    <span className="font-semibold">{plan.name}</span>
                                    {plan.isDefault && (
                                        <span className="mt-1 flex flex-wrap gap-1.5">
                                            <DefaultPlanPill />
                                        </span>
                                    )}
                                </td>
                                <td className="col-figure">
                                    <CellLabel icon={<Gauge className="size-3.5" aria-hidden="true" />}>
                                        {t((d) => d.pages.companiesAccess.perMinute)}
                                    </CellLabel>
                                    {limit(plan.requestsPerMinute)}
                                </td>
                                <td className="col-figure">
                                    <CellLabel icon={<CalendarDays className="size-3.5" aria-hidden="true" />}>
                                        {t((d) => d.pages.companiesAccess.perDay)}
                                    </CellLabel>
                                    {limit(plan.requestsPerDay)}
                                </td>
                                <td className="col-figure">
                                    <CellLabel icon={<KeyRound className="size-3.5" aria-hidden="true" />}>
                                        {t((d) => d.pages.companiesAccess.keysPerAccount)}
                                    </CellLabel>
                                    {limit(plan.keysPerAccount)}
                                </td>
                                <td className="col-figure">
                                    <CellLabel icon={<Banknote className="size-3.5" aria-hidden="true" />}>
                                        {t((d) => d.pages.companiesAccess.price)}
                                    </CellLabel>
                                    {plan.monthlyPriceBani === null
                                        ? t((d) => d.pages.companiesAccess.free)
                                        : formatMinor(plan.monthlyPriceBani, 'RON', locale)}
                                </td>
                                <td className="col-figure">
                                    <CellLabel icon={<Users className="size-3.5" aria-hidden="true" />}>
                                        {t((d) => d.pages.companiesAccess.columns.accounts)}
                                    </CellLabel>
                                    {formatNumber(plan.accounts, locale)}
                                </td>
                                <td className="col-end text-right">
                                    <ActionGroup
                                        collapse
                                        menuLabel={plan.name}
                                        actions={[
                                            {
                                                key: 'edit',
                                                label: t((d) => d.pages.companiesAccess.edit),
                                                icon: <Pencil className="size-3.5" aria-hidden="true" />,
                                                onClick: () => {
                                                    setEditingPlan(plan);
                                                },
                                            },
                                            ...(plan.isDefault
                                                ? []
                                                : [
                                                      {
                                                          key: 'default',
                                                          label: t((d) => d.pages.companiesAccess.makeDefault),
                                                          icon: <Star className="size-3.5" aria-hidden="true" />,
                                                          onClick: () => {
                                                              makeDefault(plan);
                                                          },
                                                      },
                                                      {
                                                          key: 'delete',
                                                          label: t((d) => d.pages.companiesAccess.delete),
                                                          icon: <Trash2 className="size-3.5" aria-hidden="true" />,
                                                          tone: 'destructive' as const,
                                                          disabled: plan.accounts > 0,
                                                          ...(plan.accounts > 0
                                                              ? { title: t((d) => d.pages.companiesAccess.planInUse) }
                                                              : {}),
                                                          onClick: () => {
                                                              setDeleting(plan);
                                                          },
                                                      },
                                                  ]),
                                        ]}
                                    />
                                </td>
                            </tr>
                        ))}
                    </DataTable>
                )}
            </Panel>

            {editingPlan !== undefined && (
                <PlanDialog
                    plan={editingPlan}
                    onClose={() => {
                        setEditingPlan(undefined);
                    }}
                    onSaved={load}
                />
            )}

            {newAccount && overview !== null && (
                <AccountDialog
                    account={null}
                    plans={overview.plans}
                    onClose={() => {
                        setNewAccount(false);
                    }}
                    // A new account has no key yet, and keys are made on its own page: go there.
                    onSaved={(id) => {
                        router.visit(apiAccountHref(id));
                    }}
                />
            )}

            <ConfirmDialog
                open={deleting !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setDeleting(null);
                    }
                }}
                title={t((d) => d.pages.companiesAccess.deletePlanTitle).replace('{name}', deleting?.name ?? '')}
                description={t((d) => d.pages.companiesAccess.deletePlanHint)}
                confirmLabel={t((d) => d.pages.companiesAccess.delete)}
                cancelLabel={t((d) => d.common.cancel)}
                onConfirm={async () => {
                    if (deleting === null) {
                        return;
                    }

                    try {
                        await deletePlan(deleting.id);
                        setDeleting(null);
                        load();
                    } catch (cause: unknown) {
                        toast.error(describeApiFailure(cause, t));
                        throw cause;
                    }
                }}
            />
        </Page>
    );
}
