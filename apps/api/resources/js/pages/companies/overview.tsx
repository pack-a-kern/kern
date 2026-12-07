import { router } from '@inertiajs/react';
import { useCallback, useEffect, useState, type JSX } from 'react';
import {
    Building2,
    CalendarDays,
    CircleCheck,
    Clock,
    Database,
    Download,
    ExternalLink,
    FileText,
    Gavel,
    HardDrive,
    History,
    Landmark,
    Receipt,
    Rows3,
} from 'lucide-react';
import { toast } from 'sonner';

import { evidenceDownloadUrl, getCompaniesStatus } from '../../api/companiesApi';
import {
    Detail,
    DetailList,
    EmptyState,
    Facts,
    EventTime,
    Page,
    Panel,
    PanelButton,
    Row,
    RowList,
    Stat,
    StatGrid,
    Status,
    type StatusTone,
} from '../../components/panel';
import { Skeleton } from '../../components/ui/skeleton';
import { useTranslation } from '../../i18n';
import { describeApiFailure } from '../../lib/apiErrors';
import { formatBytes, formatDate, formatNumber } from '../../lib/format';
import { ApiError } from '../../lib/http';
import type { CompaniesStatus, CompanySourceRun, CompanySourceState } from '../../types/companies';

/** The four tables a reader comes to count; the rest are reference data listed beside them. */
const HEADLINE_TABLES = ['companies', 'financials', 'procurement', 'court_cases'] as const;
const REFERENCE_TABLES = [
    'direct_acquisitions',
    'payers',
    'tax_status',
    'authorized_caen',
    'caen_codes',
    'territorial_units',
] as const;

/**
 * The company register — what kern/companies holds and how fresh each source is.
 *
 * ## One card per source, nothing behind a click
 *
 * Each card says what happened last and what the record now rests on: the latest run, and the file of the
 * latest successful import — its name, size, publication date, a link to the original on the publisher's
 * site and a download of the copy kept as evidence. Under it, the source's latest few runs, newest first.
 * Running an import is not here — each source is a task on the Tasks screen, where its schedule and run
 * button live; this screen answers "what do we have, and from which file".
 *
 * The reference data — SIRUTA, its coordinates, CAEN and the taxpayer register — is loaded by one task, so it is
 * one card, first: a line per part, each with its own file and copy.
 *
 * ## What it shows of the evidence
 *
 * A download, by the run — never the storage path, which stays on the server. The original's address comes
 * from the publisher's catalogue, outside data, so it is linked only when it is a plain web address.
 */
function CompaniesOverviewBody(): JSX.Element {
    const { t, locale } = useTranslation();

    const [status, setStatus] = useState<CompaniesStatus | null>(null);
    const [forbidden, setForbidden] = useState(false);

    const describeFailure = useCallback((cause: unknown): string => describeApiFailure(cause, t), [t]);

    useEffect(() => {
        let active = true;

        getCompaniesStatus().then(
            (loaded) => {
                if (active) {
                    setStatus(loaded);
                }
            },
            (cause: unknown) => {
                if (!active) {
                    return;
                }

                if (cause instanceof ApiError && cause.status === 403) {
                    setForbidden(true);

                    return;
                }

                toast.error(
                    t((d) => d.pages.companiesOverview.loadFailed),
                    { description: describeFailure(cause) },
                );
            },
        );

        return () => {
            active = false;
        };
    }, [describeFailure, t]);

    if (forbidden) {
        return <p className="note p-4">{t((d) => d.pages.companiesOverview.forbidden)}</p>;
    }

    /** A table the server did not report is unknown, so an em dash — never a zero. An estimate is marked ≈. */
    const count = (table: string): string => {
        const value = status?.tables[table];

        if (typeof value !== 'number') {
            return '—';
        }

        // An estimate is marked as one; an exact zero is still just zero.
        return status?.tablesEstimated === true && value > 0
            ? `≈ ${formatNumber(value, locale)}`
            : formatNumber(value, locale);
    };

    const references = status?.sources.filter((source) => source.group === 'references') ?? [];

    const headlineIcon = {
        companies: <Building2 className="size-4" />,
        financials: <Landmark className="size-4" />,
        procurement: <Receipt className="size-4" />,
        court_cases: <Gavel className="size-4" />,
    } as const;

    return (
        <div className="page-stack">
            <StatGrid>
                {HEADLINE_TABLES.map((table) => (
                    <Stat
                        key={table}
                        icon={headlineIcon[table]}
                        tone={table === 'companies' ? 'accent' : 'neutral'}
                        {...(table === 'companies' ? { className: 'stat-primary' } : {})}
                        label={t((d) => d.pages.companiesOverview.tables[table] ?? table)}
                        value={count(table)}
                    />
                ))}
            </StatGrid>

            {status === null ? (
                <div className="space-y-2">
                    {[0, 1, 2].map((index) => (
                        <Skeleton key={index} className="tile h-40 w-full" />
                    ))}
                </div>
            ) : status.sources.length === 0 ? (
                <Panel title={t((d) => d.pages.companiesOverview.empty)} icon={<Database className="size-4" />}>
                    <EmptyState
                        icon={<Database className="size-5" />}
                        title={t((d) => d.pages.companiesOverview.empty)}
                        description={t((d) => d.pages.companiesOverview.emptyHint)}
                        action={
                            <PanelButton
                                primary
                                onClick={() => {
                                    router.visit('/companies/imports');
                                }}
                            >
                                {t((d) => d.pages.companiesOverview.openImports)}
                            </PanelButton>
                        }
                    />
                </Panel>
            ) : (
                <>
                    {references.length === 0 ? null : <ReferencesCard parts={references} />}
                    {status.sources
                        .filter((source) => source.group === null)
                        .map((source) => (
                            <SourceCard key={source.source} source={source} />
                        ))}
                </>
            )}

            <Panel
                title={t((d) => d.pages.companiesOverview.referenceTitle)}
                description={t((d) => d.pages.companiesOverview.referenceDescription)}
                icon={<Database className="size-4" />}
            >
                <DetailList split>
                    {REFERENCE_TABLES.map((table) => (
                        <Detail key={table} label={t((d) => d.pages.companiesOverview.tables[table] ?? table)}>
                            <span className="tabular-nums">{count(table)}</span>
                        </Detail>
                    ))}
                </DetailList>
            </Panel>
        </div>
    );
}

/**
 * One source: its latest run, the file its latest successful import read (or, before any success, the file
 * of its latest run), and its recent runs.
 */
function SourceCard({ source }: { source: CompanySourceState }): JSX.Element {
    const { t, locale } = useTranslation();
    const latest = source.latest;
    const file = source.lastSuccess ?? latest;

    return (
        <Panel
            title={t((d) => d.pages.companiesOverview.sources[source.source] ?? source.source)}
            icon={<FileText className="size-4" />}
            help={t((d) => d.pages.companiesOverview.sourcesHelp)}
            aside={<RunStatus run={latest} />}
        >
            <div className="space-y-4">
                <Facts
                    items={[
                        {
                            icon: Clock,
                            label: t((d) => d.pages.companiesOverview.lastRun),
                            value: (
                                <span className="inline-flex flex-wrap items-baseline gap-x-2">
                                    <EventTime iso={latest.startedAt} />
                                    <Duration seconds={latest.durationSeconds} />
                                </span>
                            ),
                        },
                        {
                            icon: CircleCheck,
                            label: t((d) => d.pages.companiesOverview.lastImport),
                            value:
                                source.lastSuccess === null ? (
                                    t((d) => d.pages.companiesOverview.never)
                                ) : (
                                    <EventTime iso={source.lastSuccess.finishedAt ?? source.lastSuccess.startedAt} />
                                ),
                        },
                        source.lastSuccess === null
                            ? null
                            : {
                                  icon: Rows3,
                                  label: t((d) => d.pages.companiesOverview.rows),
                                  value: formatNumber(source.lastSuccess.rowsWritten, locale),
                              },
                        {
                            icon: FileText,
                            label: t((d) => d.pages.companiesOverview.file),
                            value: file.resourceName ?? file.resourceId ?? '—',
                            mono: true,
                        },
                        file.bytes === null
                            ? null
                            : {
                                  icon: HardDrive,
                                  label: t((d) => d.pages.companiesOverview.size),
                                  value: formatBytes(file.bytes, locale),
                              },
                        file.resourceModifiedAt === null
                            ? null
                            : {
                                  icon: CalendarDays,
                                  label: t((d) => d.pages.companiesOverview.published),
                                  value: formatDate(file.resourceModifiedAt, locale),
                              },
                        originalUrl(file) === null
                            ? null
                            : {
                                  icon: ExternalLink,
                                  label: t((d) => d.pages.companiesOverview.original),
                                  value: (
                                      <OriginalLink
                                          run={file}
                                          label={t((d) => d.pages.companiesOverview.openOriginal)}
                                      />
                                  ),
                              },
                        {
                            icon: Download,
                            label: t((d) => d.pages.companiesOverview.evidence),
                            value: <EvidenceLink run={file} />,
                        },
                    ]}
                />

                {latest.message === null || latest.status === 'success' ? null : (
                    <p className="note break-words">{latest.message}</p>
                )}

                <div>
                    <p className="eyebrow mb-1 inline-flex items-center gap-1">
                        <History className="size-3.5" aria-hidden="true" />
                        {t((d) => d.pages.companiesOverview.recentRuns)}
                    </p>
                    <RowList>
                        {source.recent.map((run) => (
                            <Row
                                key={run.id}
                                title={<EventTime iso={run.startedAt} />}
                                subtitle={runSummary(
                                    run,
                                    locale,
                                    t((d) => d.pages.companiesOverview.rows),
                                )}
                                status={<RunStatus run={run} />}
                            >
                                <span className="inline-flex items-center gap-3">
                                    <Duration seconds={run.durationSeconds} />
                                    {originalUrl(run) === null ? null : (
                                        <OriginalLink run={run} label={t((d) => d.pages.companiesOverview.original)} />
                                    )}
                                    {run.hasEvidence ? <EvidenceLink run={run} /> : null}
                                </span>
                            </Row>
                        ))}
                    </RowList>
                </div>
            </div>
        </Panel>
    );
}

/**
 * The reference data's sources as one card: a line per part with its latest run, what its last import wrote, and
 * the file it read — the original and our copy. The card's own status is the most pressing of its parts'.
 */
function ReferencesCard({ parts }: { parts: CompanySourceState[] }): JSX.Element {
    const { t, locale } = useTranslation();
    const rows = t((d) => d.pages.companiesOverview.rows);
    const pressing =
        parts.find((part) => part.latest.status === 'failed') ??
        parts.find((part) => part.latest.status === 'running') ??
        parts[0];

    return (
        <Panel
            title={t((d) => d.pages.companiesOverview.referencesTitle)}
            description={t((d) => d.pages.companiesOverview.referencesDescription)}
            icon={<Database className="size-4" />}
            help={t((d) => d.pages.companiesOverview.sourcesHelp)}
            {...(pressing === undefined ? {} : { aside: <RunStatus run={pressing.latest} /> })}
        >
            <RowList>
                {parts.map((part) => {
                    const file = part.lastSuccess ?? part.latest;

                    return (
                        <Row
                            key={part.source}
                            title={t((d) => d.pages.companiesOverview.sources[part.source] ?? part.source)}
                            subtitle={
                                part.latest.status === 'failed' && part.latest.message !== null
                                    ? part.latest.message
                                    : [
                                          file.resourceName ?? file.resourceId,
                                          part.lastSuccess === null
                                              ? t((d) => d.pages.companiesOverview.never)
                                              : `${formatNumber(part.lastSuccess.rowsWritten, locale)} ${rows.toLowerCase()}`,
                                      ]
                                          .filter((piece) => piece !== null)
                                          .join(' – ')
                            }
                            status={<RunStatus run={part.latest} />}
                        >
                            <span className="inline-flex flex-wrap items-center gap-3">
                                <EventTime iso={part.latest.startedAt} />
                                {originalUrl(file) === null ? null : (
                                    <OriginalLink run={file} label={t((d) => d.pages.companiesOverview.original)} />
                                )}
                                {file.hasEvidence ? <EvidenceLink run={file} /> : null}
                            </span>
                        </Row>
                    );
                })}
            </RowList>
        </Panel>
    );
}

function RunStatus({ run }: { run: CompanySourceRun }): JSX.Element {
    const { t } = useTranslation();

    return (
        <Status tone={runTone(run.status)}>
            {t((d) => d.pages.companiesOverview.statuses[run.status] ?? run.status)}
        </Status>
    );
}

/** The copy of the file kept as evidence, downloaded through the server; or a note that none was kept. */
function EvidenceLink({ run }: { run: CompanySourceRun }): JSX.Element {
    const { t } = useTranslation();

    if (!run.hasEvidence) {
        return <span className="note">{t((d) => d.pages.companiesOverview.noEvidence)}</span>;
    }

    return (
        <a className="text-info inline-flex items-center gap-1" href={evidenceDownloadUrl(run.id)} download>
            <Download className="size-3" aria-hidden="true" />
            {t((d) => d.pages.companiesOverview.downloadEvidence)}
        </a>
    );
}

/** How long a run took, as minutes and seconds; nothing for one still running. */
function Duration({ seconds }: { seconds: number | null }): JSX.Element | null {
    if (seconds === null) {
        return null;
    }

    const minutes = Math.floor(seconds / 60);
    const rest = seconds % 60;

    return (
        <span className="note tabular-nums">
            {minutes > 0 ? `${String(minutes)} min ${String(rest)} s` : `${String(rest)} s`}
        </span>
    );
}

/** A recent run in a line: its message when it has one (a failure, a skip, a sync's tally), else its rows. */
function runSummary(run: CompanySourceRun, locale: string, rowsLabel: string): string {
    return run.message ?? `${formatNumber(run.rowsWritten, locale)} ${rowsLabel.toLowerCase()}`;
}

/**
 * The address of the file a run read, on the publisher's site — only when it is a plain web address: it comes
 * from the publisher's catalogue, outside data, so anything else (a `javascript:` link) is never made a link.
 */
function originalUrl(run: CompanySourceRun): string | null {
    return run.resourceUrl !== null && /^https?:\/\//i.test(run.resourceUrl) ? run.resourceUrl : null;
}

/** The file a run read, opened on the publisher's site in a new tab. */
function OriginalLink({ run, label }: { run: CompanySourceRun; label: string }): JSX.Element | null {
    const url = originalUrl(run);

    return url === null ? null : (
        <a className="text-info inline-flex items-center gap-1" href={url} target="_blank" rel="noopener noreferrer">
            <ExternalLink className="size-3" aria-hidden="true" />
            {label}
        </a>
    );
}

/** A run that read a file unchanged since the last success did its job: it is fine, not idle. */
function runTone(status: string): StatusTone {
    switch (status) {
        case 'success':
        case 'skipped_unchanged':
            return 'ok';
        case 'failed':
            return 'bad';
        case 'running':
            return 'warn';
        default:
            return 'idle';
    }
}

export default function CompaniesOverview(): JSX.Element {
    const { t } = useTranslation();

    return (
        <Page title={t((d) => d.pages.companiesOverview.title)} lede={t((d) => d.pages.companiesOverview.description)}>
            <CompaniesOverviewBody />
        </Page>
    );
}
