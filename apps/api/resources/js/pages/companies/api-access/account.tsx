import { Link, router } from '@inertiajs/react';
import { API_ACCESS } from '../../../lib/apiAccessLinks';
import {
    Activity,
    ArrowLeft,
    Ban,
    CalendarClock,
    CalendarDays,
    ChartColumn,
    CircleCheck,
    Clock,
    Gauge,
    KeyRound,
    Pencil,
    Plus,
    Trash2,
} from 'lucide-react';
import { useCallback, useEffect, useState, type JSX } from 'react';
import { toast } from 'sonner';

import { deleteAccount, getAccessAccount, revokeApiKey, setAccountBlocked } from '../../../api/companiesApi';
import { AccountKindPill, AccountStatePill, PlanPill } from '../../../components/companies/AccessBadges';
import AccountDialog from '../../../components/companies/AccountDialog';
import UsageChart from '../../../components/companies/UsageChart';
import NewKeyDialog from '../../../components/companies/NewKeyDialog';
import ConfirmDialog from '../../../components/ConfirmDialog';
import ErrorText from '../../../components/ErrorText';
import {
    ActionGroup,
    CellLabel,
    DataTable,
    EmptyState,
    EventTime,
    Facts,
    Page,
    Panel,
    PanelButton,
    Stat,
    StatGrid,
    TableSkeleton,
} from '../../../components/panel';
import { useTranslation } from '../../../i18n';
import { describeApiFailure } from '../../../lib/apiErrors';
import { formatDate, formatNumber } from '../../../lib/format';
import type { AccessAccountDetail, AccessKey } from '../../../types/companiesAccess';

const BACK = API_ACCESS;

/**
 * One API account: what it is and which plan holds it, its keys — made here, shown once, revoked here — and what
 * it used day by day. Blocking refuses every key at once and is undone by unblocking; deleting takes the account,
 * its keys and its usage for good. Every change asks for the password or code again and is audited.
 */
export default function CompaniesAccount({ accountId }: { accountId: string }): JSX.Element {
    const { t, locale } = useTranslation();
    // Each answer is kept with the account it is for, and shown only while that account is the page's: a visit
    // to another reuses this page, and nothing of the last one may stay on screen while the next one loads.
    const [loaded, setLoaded] = useState<{ id: string; detail: AccessAccountDetail } | null>(null);
    const [failed, setFailed] = useState<{ id: string; message: string } | null>(null);
    const detail = loaded?.id === accountId ? loaded.detail : null;
    const failure = failed?.id === accountId ? failed.message : null;
    const [editing, setEditing] = useState(false);
    const [issuing, setIssuing] = useState(false);
    const [revoking, setRevoking] = useState<AccessKey | null>(null);
    const [confirming, setConfirming] = useState<'block' | 'delete' | null>(null);

    // Bumped after a change, to read the account again.
    const [version, setVersion] = useState(0);
    const load = useCallback((): void => {
        setVersion((current) => current + 1);
    }, []);

    useEffect(() => {
        let active = true;

        getAccessAccount(accountId).then(
            (answer) => {
                if (active) {
                    setLoaded({ id: accountId, detail: answer });
                    setFailed(null);
                }
            },
            (cause: unknown) => {
                if (!active) {
                    return;
                }
                setFailed({ id: accountId, message: describeApiFailure(cause, t) });
            },
        );

        return () => {
            active = false;
        };
    }, [accountId, version, t]);

    // The way back is the panel's own mark, as on every detail page.
    const back = (
        <Link
            href={BACK}
            className="grid size-full place-items-center"
            aria-label={t((d) => d.pages.companiesAccount.back)}
        >
            <ArrowLeft className="size-4" aria-hidden="true" />
        </Link>
    );

    if (detail === null) {
        return (
            <Page title={t((d) => d.pages.companiesAccount.title)}>
                <Panel icon={back} title={t((d) => d.pages.companiesAccount.accountTitle)}>
                    {failure === null ? (
                        <TableSkeleton />
                    ) : (
                        <EmptyState icon={<KeyRound className="size-5" />} title={failure} />
                    )}
                </Panel>
            </Page>
        );
    }

    const { account, keys } = detail;
    const blocked = account.blockedAt !== null;
    const plan = detail.plans.find((candidate) => candidate.id === account.plan.id) ?? null;
    const keyLimit = plan?.keysPerAccount ?? null;
    const atKeyLimit = keyLimit !== null && keys.length >= keyLimit;
    const limit = (value: number | null | undefined): string =>
        value == null ? t((d) => d.pages.companiesAccess.unlimited) : formatNumber(value, locale);
    // A figure's limit under it, only where there is one: "no limit" under every tile says nothing.
    const ofLimit = (value: number | null | undefined): { sub?: string } =>
        value == null ? {} : { sub: t((d) => d.pages.companiesAccount.ofLimit).replace('{limit}', limit(value)) };

    return (
        <Page title={t((d) => d.pages.companiesAccount.title)} lede={t((d) => d.pages.companiesAccount.description)}>
            {/* A reload that failed over what is already shown: it stays, marked as not refreshed. */}
            <ErrorText message={failure} />
            <Panel
                title={account.name}
                description={t((d) => d.pages.companiesAccount.accountTitle)}
                icon={back}
                aside={
                    <ActionGroup
                        collapse
                        menuLabel={account.name}
                        actions={[
                            {
                                key: 'edit',
                                label: t((d) => d.pages.companiesAccess.edit),
                                icon: <Pencil className="size-3.5" aria-hidden="true" />,
                                onClick: () => {
                                    setEditing(true);
                                },
                            },
                            blocked
                                ? {
                                      key: 'unblock',
                                      label: t((d) => d.pages.companiesAccount.unblock),
                                      icon: <CircleCheck className="size-3.5" aria-hidden="true" />,
                                      onClick: () => {
                                          setAccountBlocked(account.id, false).then(load, (cause: unknown) => {
                                              toast.error(describeApiFailure(cause, t));
                                          });
                                      },
                                  }
                                : {
                                      key: 'block',
                                      label: t((d) => d.pages.companiesAccount.block),
                                      icon: <Ban className="size-3.5" aria-hidden="true" />,
                                      tone: 'destructive' as const,
                                      onClick: () => {
                                          setConfirming('block');
                                      },
                                  },
                            {
                                key: 'delete',
                                label: t((d) => d.pages.companiesAccess.delete),
                                icon: <Trash2 className="size-3.5" aria-hidden="true" />,
                                tone: 'destructive' as const,
                                onClick: () => {
                                    setConfirming('delete');
                                },
                            },
                        ]}
                    />
                }
            >
                <div className="space-y-4">
                    <div className="flex flex-wrap gap-1.5">
                        <AccountStatePill blocked={blocked} />
                        <PlanPill name={account.plan.name} />
                        <AccountKindPill kind={account.kind} />
                    </div>
                    <StatGrid className="stat-grid-thirds">
                        <Stat
                            icon={<Activity className="size-4" />}
                            label={t((d) => d.pages.companiesAccess.columns.today)}
                            value={formatNumber(detail.requestsToday, locale)}
                            {...ofLimit(plan?.requestsPerDay)}
                        />
                        <Stat
                            icon={<CalendarClock className="size-4" />}
                            label={t((d) => d.pages.companiesAccess.columns.window).replace(
                                '{days}',
                                String(detail.usageDays),
                            )}
                            value={formatNumber(detail.requestsWindow, locale)}
                        />
                        <Stat
                            icon={<KeyRound className="size-4" />}
                            tone={atKeyLimit ? 'destructive' : 'neutral'}
                            label={t((d) => d.pages.companiesAccount.keysTitle)}
                            value={formatNumber(keys.length, locale)}
                            {...ofLimit(keyLimit)}
                        />
                    </StatGrid>
                    <Facts
                        items={[
                            {
                                icon: Gauge,
                                label: t((d) => d.pages.companiesAccess.perMinute),
                                value: limit(plan?.requestsPerMinute),
                            },
                            {
                                icon: CalendarDays,
                                label: t((d) => d.pages.companiesAccount.created),
                                value: formatDate(account.createdAt, locale),
                            },
                        ]}
                    />
                </div>
            </Panel>

            <Panel
                title={t((d) => d.pages.companiesAccount.keysTitle)}
                description={t((d) => d.pages.companiesAccount.keysDescription)}
                icon={<KeyRound className="size-4" />}
                flush
                aside={
                    <PanelButton
                        aria-label={t((d) => d.pages.companiesAccount.keyNew)}
                        primary
                        disabled={atKeyLimit}
                        {...(atKeyLimit
                            ? {
                                  title: t((d) => d.pages.companiesAccount.keyLimitReached).replace(
                                      '{limit}',
                                      String(keyLimit),
                                  ),
                              }
                            : {})}
                        onClick={() => {
                            setIssuing(true);
                        }}
                    >
                        <Plus className="size-3.5" aria-hidden="true" />
                        <span className="hidden sm:inline">{t((d) => d.pages.companiesAccount.keyNew)}</span>
                    </PanelButton>
                }
            >
                {keys.length === 0 ? (
                    <EmptyState
                        icon={<KeyRound className="size-5" />}
                        title={t((d) => d.pages.companiesAccount.keysNone)}
                        description={t((d) => d.pages.companiesAccount.keysNoneHint)}
                    />
                ) : (
                    <DataTable
                        stacked
                        head={
                            <>
                                <th>{t((d) => d.pages.companiesAccount.keyName)}</th>
                                <th>{t((d) => d.pages.companiesAccount.created)}</th>
                                <th>{t((d) => d.pages.companiesAccount.lastUsed)}</th>
                                <th
                                    className="col-end"
                                    aria-label={t((d) => d.pages.companiesAccess.columns.actions)}
                                />
                            </>
                        }
                    >
                        {keys.map((key) => (
                            <tr key={key.id}>
                                <td className="col-primary">
                                    <span className="inline-flex items-center gap-2 font-semibold">
                                        <KeyRound className="text-muted-foreground size-3.5" aria-hidden="true" />
                                        {key.name}
                                    </span>
                                </td>
                                <td>
                                    <CellLabel icon={<CalendarDays className="size-3.5" aria-hidden="true" />}>
                                        {t((d) => d.pages.companiesAccount.created)}
                                    </CellLabel>
                                    {formatDate(key.createdAt, locale)}
                                </td>
                                <td>
                                    <CellLabel icon={<Clock className="size-3.5" aria-hidden="true" />}>
                                        {t((d) => d.pages.companiesAccount.lastUsed)}
                                    </CellLabel>
                                    {key.lastUsedAt === null ? (
                                        <span className="note">{t((d) => d.pages.companiesAccount.neverUsed)}</span>
                                    ) : (
                                        <EventTime iso={key.lastUsedAt} />
                                    )}
                                </td>
                                <td className="col-end text-right">
                                    <ActionGroup
                                        collapse
                                        menuLabel={key.name}
                                        actions={[
                                            {
                                                key: 'revoke',
                                                label: t((d) => d.pages.companiesAccount.revoke),
                                                icon: <Trash2 className="size-3.5" aria-hidden="true" />,
                                                tone: 'destructive' as const,
                                                onClick: () => {
                                                    setRevoking(key);
                                                },
                                            },
                                        ]}
                                    />
                                </td>
                            </tr>
                        ))}
                    </DataTable>
                )}
            </Panel>

            <Panel
                title={t((d) => d.pages.companiesAccount.usageTitle)}
                description={t((d) => d.pages.companiesAccount.usageDescription).replace(
                    '{days}',
                    String(detail.usageDays),
                )}
                icon={<ChartColumn className="size-4" />}
            >
                {detail.requestsWindow === 0 ? (
                    <EmptyState
                        icon={<ChartColumn className="size-5" />}
                        title={t((d) => d.pages.companiesAccount.usageNone)}
                    />
                ) : (
                    <UsageChart days={detail.usageByDay} dailyLimit={plan?.requestsPerDay ?? null} />
                )}
            </Panel>

            {editing && (
                <AccountDialog
                    account={account}
                    plans={detail.plans}
                    onClose={() => {
                        setEditing(false);
                    }}
                    onSaved={load}
                />
            )}

            <NewKeyDialog open={issuing} onOpenChange={setIssuing} accountId={account.id} onIssued={load} />

            <ConfirmDialog
                open={revoking !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setRevoking(null);
                    }
                }}
                title={t((d) => d.pages.companiesAccount.revokeTitle).replace('{name}', revoking?.name ?? '')}
                description={t((d) => d.pages.companiesAccount.revokeHint)}
                confirmLabel={t((d) => d.pages.companiesAccount.revoke)}
                cancelLabel={t((d) => d.common.cancel)}
                onConfirm={async () => {
                    if (revoking === null) {
                        return;
                    }

                    try {
                        await revokeApiKey(account.id, revoking.id);
                        setRevoking(null);
                        load();
                    } catch (cause: unknown) {
                        toast.error(describeApiFailure(cause, t));
                        throw cause;
                    }
                }}
            />

            <ConfirmDialog
                open={confirming !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setConfirming(null);
                    }
                }}
                title={t((d) =>
                    confirming === 'delete'
                        ? d.pages.companiesAccount.deleteTitle
                        : d.pages.companiesAccount.blockTitle,
                ).replace('{name}', account.name)}
                description={t((d) =>
                    confirming === 'delete' ? d.pages.companiesAccount.deleteHint : d.pages.companiesAccount.blockHint,
                )}
                confirmLabel={t((d) =>
                    confirming === 'delete' ? d.pages.companiesAccess.delete : d.pages.companiesAccount.block,
                )}
                cancelLabel={t((d) => d.common.cancel)}
                {...(confirming === 'delete'
                    ? {
                          requireText: account.name,
                          requireTextLabel: t((d) => d.pages.companiesAccount.deleteType).replace(
                              '{name}',
                              account.name,
                          ),
                      }
                    : {})}
                onConfirm={async () => {
                    try {
                        if (confirming === 'delete') {
                            await deleteAccount(account.id);
                            router.visit(BACK);

                            return;
                        }

                        await setAccountBlocked(account.id, true);
                        setConfirming(null);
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
