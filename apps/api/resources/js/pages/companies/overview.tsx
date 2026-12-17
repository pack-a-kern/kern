import { router } from '@inertiajs/react';
import { useCallback, useEffect, useState, type JSX, type ReactNode } from 'react';
import {
    Building2,
    CircleCheck,
    CloudOff,
    Database,
    Download,
    ExternalLink,
    FileText,
    Files,
    Gavel,
    History,
    Landmark,
    Receipt,
} from 'lucide-react';
import { toast } from 'sonner';

import { evidenceDownloadUrl, getCompaniesStatus, getSourceFiles } from '../../api/companiesApi';
import Pagination from '../../components/Pagination';
import {
    ActionGroup,
    CellLabel,
    DataTable,
    Detail,
    DetailList,
    EmptyState,
    EventTime,
    Page,
    Panel,
    PanelButton,
    PanelDialog,
    Pill,
    Stat,
    StatGrid,
    Status,
    TableSkeleton,
    type StatusTone,
} from '../../components/panel';
import { STATUS_DOT } from '../../components/panel/statusTone';
import { Skeleton } from '../../components/ui/skeleton';
import { Tooltip, TooltipContent, TooltipTrigger } from '../../components/ui/tooltip';
import { useTranslation } from '../../i18n';
import { describeApiFailure } from '../../lib/apiErrors';
import { cn } from '../../lib/utils';
import { formatBytes, formatDate, formatDateTime, formatNumber } from '../../lib/format';
import { ApiError } from '../../lib/http';
import type { CompaniesStatus, CompanySourceFiles, CompanySourceRun, CompanySourceState } from '../../types/companies';
import { NoAccess, RequirePermission } from '../../components/NoAccess';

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
 * ## A table of sources, the files behind a button
 *
 * Each source is one line: its state, when it last imported and how much, the file the record now rests on
 * (name, publication date, size), its latest runs as a strip of marks — each one's time, length and message a
 * hover away — and a button to its files. The reference data (SIRUTA, its coordinates, CAEN and the taxpayer
 * register) is loaded by one task, so its parts are one table, first. Running an import is not here: each source
 * is a task on the Tasks screen; this screen answers "what do we have, and from which file".
 *
 * ## The files
 *
 * Every file a source has imported and kept a copy of, newest first, a page at a time, in a dialog: each with the
 * original on the publisher's site and our copy to download. The copy is downloaded by its run — never the
 * storage path, which stays on the server. The original's address comes from the publisher's catalogue, outside
 * data, so it is linked only when it is a plain web address.
 */
function CompaniesOverviewBody(): JSX.Element {
    const { t, locale } = useTranslation();

    const [status, setStatus] = useState<CompaniesStatus | null>(null);
    const [forbidden, setForbidden] = useState(false);
    const [filesOf, setFilesOf] = useState<CompanySourceState | null>(null);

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
        return <NoAccess message={t((d) => d.pages.companiesOverview.forbidden)} />;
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
                                    router.visit('/admin/tasks');
                                }}
                            >
                                {t((d) => d.pages.companiesOverview.openTasks)}
                            </PanelButton>
                        }
                    />
                </Panel>
            ) : (
                <>
                    {references.length === 0 ? null : (
                        <SourcesPanel
                            title={t((d) => d.pages.companiesOverview.referencesTitle)}
                            description={t((d) => d.pages.companiesOverview.referencesDescription)}
                            icon={<Database className="size-4" />}
                            sources={references}
                            onFiles={setFilesOf}
                        />
                    )}
                    <SourcesPanel
                        title={t((d) => d.pages.companiesOverview.sourcesTitle)}
                        icon={<FileText className="size-4" />}
                        sources={status.sources.filter((source) => source.group === null)}
                        onFiles={setFilesOf}
                    />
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

            {/* Keyed by the source, so another source's files open on their own first page. */}
            <SourceFilesDialog
                key={filesOf?.source ?? ''}
                source={filesOf}
                onClose={() => {
                    setFilesOf(null);
                }}
            />
        </div>
    );
}

/** A table of sources, one line each; empty sources (none in the group) draw nothing. */
function SourcesPanel(props: {
    title: string;
    description?: string;
    icon: ReactNode;
    sources: CompanySourceState[];
    onFiles: (source: CompanySourceState) => void;
}): JSX.Element | null {
    const { t } = useTranslation();

    if (props.sources.length === 0) {
        return null;
    }

    return (
        <Panel
            title={props.title}
            {...(props.description === undefined ? {} : { description: props.description })}
            icon={props.icon}
            help={t((d) => d.pages.companiesOverview.sourcesHelp)}
            flush
        >
            <DataTable
                stacked
                head={
                    <>
                        <th>{t((d) => d.pages.companiesOverview.columns.source)}</th>
                        <th>{t((d) => d.pages.companiesOverview.columns.lastImport)}</th>
                        <th>{t((d) => d.pages.companiesOverview.columns.file)}</th>
                        <th>{t((d) => d.pages.companiesOverview.columns.runs)}</th>
                        <th />
                    </>
                }
            >
                {props.sources.map((source) => (
                    <SourceRow key={source.source} source={source} onFiles={props.onFiles} />
                ))}
            </DataTable>
        </Panel>
    );
}

/**
 * One source: its state (and why, when it failed), its last import and what it wrote, the file the record rests
 * on — the latest success's, or before any, the latest run's — its runs, and its files.
 */
function SourceRow({
    source,
    onFiles,
}: {
    source: CompanySourceState;
    onFiles: (source: CompanySourceState) => void;
}): JSX.Element {
    const { t, locale } = useTranslation();
    const { latest, lastSuccess } = source;
    const file = lastSuccess ?? latest;
    const fileName = file.resourceName ?? file.resourceId;
    const fileFacts = [
        file.resourceModifiedAt === null ? null : formatDate(file.resourceModifiedAt, locale),
        file.bytes === null ? null : formatBytes(file.bytes, locale),
    ].filter((fact) => fact !== null);

    return (
        <tr>
            <td className="col-primary">
                <div className="font-semibold">
                    {t((d) => d.pages.companiesOverview.sources[source.source] ?? source.source)}
                </div>
                <RunStatus run={latest} />
                {latest.status === 'failed' && latest.message !== null ? (
                    <p className="text-destructive mt-1 line-clamp-2 text-xs break-words" title={latest.message}>
                        {latest.message}
                    </p>
                ) : null}
            </td>
            <td>
                <CellLabel icon={<CircleCheck className="size-3.5" aria-hidden="true" />}>
                    {t((d) => d.pages.companiesOverview.columns.lastImport)}
                </CellLabel>
                <div className="text-right sm:text-left">
                    {lastSuccess === null ? (
                        <span className="note">{t((d) => d.pages.companiesOverview.never)}</span>
                    ) : (
                        <>
                            <EventTime iso={lastSuccess.finishedAt ?? lastSuccess.startedAt} />
                            <div className="note tabular-nums">
                                {t((d) => d.pages.companiesOverview.rowsWritten).replace(
                                    '{count}',
                                    formatNumber(lastSuccess.rowsWritten, locale),
                                )}
                            </div>
                        </>
                    )}
                </div>
            </td>
            <td>
                <CellLabel icon={<FileText className="size-3.5" aria-hidden="true" />}>
                    {t((d) => d.pages.companiesOverview.columns.file)}
                </CellLabel>
                <div className="min-w-0 text-right sm:text-left">
                    <div className="max-w-64 truncate font-mono text-xs" title={fileName ?? undefined}>
                        {fileName ?? '—'}
                    </div>
                    {fileFacts.length === 0 ? null : <div className="note tabular-nums">{fileFacts.join(' · ')}</div>}
                </div>
            </td>
            <td className="col-hide">
                <RunStrip runs={source.recent} />
            </td>
            <td className="col-end">
                <PanelButton
                    inline
                    disabled={source.files === 0}
                    onClick={() => {
                        onFiles(source);
                    }}
                >
                    <Files className="size-3.5" aria-hidden="true" />
                    {t((d) => d.pages.companiesOverview.filesButton).replace(
                        '{count}',
                        formatNumber(source.files, locale),
                    )}
                </PanelButton>
            </td>
        </tr>
    );
}

/**
 * A source's latest runs as a row of marks, oldest to newest, each in its state's colour: a run of green with one
 * red reads at a glance where a list of dates does not. Each mark says the rest — its state, when, how long, its
 * message — on hover or focus, and to a screen reader as it is.
 */
function RunStrip({ runs }: { runs: CompanySourceRun[] }): JSX.Element {
    const { t, locale } = useTranslation();

    return (
        <ol className="flex items-center gap-1" aria-label={t((d) => d.pages.companiesOverview.columns.runs)}>
            {[...runs].reverse().map((run) => {
                const label = [
                    t((d) => d.pages.companiesOverview.statuses[run.status] ?? run.status),
                    formatDateTime(run.startedAt, locale),
                    duration(run.durationSeconds),
                ]
                    .filter((part) => part !== null)
                    .join(' · ');

                return (
                    <li key={run.id}>
                        <Tooltip>
                            <TooltipTrigger asChild>
                                <span
                                    tabIndex={0}
                                    aria-label={run.message === null ? label : `${label}. ${run.message}`}
                                    className={cn(
                                        'focus-ring block h-4 w-2 rounded-xs',
                                        STATUS_DOT[runTone(run.status)],
                                    )}
                                />
                            </TooltipTrigger>
                            <TooltipContent className="max-w-72">
                                <div className="font-semibold">{label}</div>
                                {run.message === null ? null : <div className="mt-0.5 break-words">{run.message}</div>}
                            </TooltipContent>
                        </Tooltip>
                    </li>
                );
            })}
        </ol>
    );
}

/** Every file a source keeps, newest first, a page at a time: each with the original and our copy. */
function SourceFilesDialog({
    source,
    onClose,
}: {
    source: CompanySourceState | null;
    onClose: () => void;
}): JSX.Element {
    const { t } = useTranslation();
    const [page, setPage] = useState(1);
    const [found, setFound] = useState<CompanySourceFiles | null>(null);
    const [failed, setFailed] = useState(false);

    useEffect(() => {
        if (source === null) {
            return;
        }

        let active = true;

        getSourceFiles(source.source, page).then(
            (loaded) => {
                if (active) {
                    setFound(loaded);
                }
            },
            (cause: unknown) => {
                if (active) {
                    setFailed(true);
                    toast.error(
                        t((d) => d.pages.companiesOverview.filesFailed),
                        { description: describeApiFailure(cause, t) },
                    );
                }
            },
        );

        return () => {
            active = false;
        };
    }, [source, page, t]);

    const name = source === null ? '' : t((d) => d.pages.companiesOverview.sources[source.source] ?? source.source);

    return (
        <PanelDialog
            open={source !== null}
            onOpenChange={(open) => {
                if (!open) {
                    onClose();
                }
            }}
            size="lg"
            title={t((d) => d.pages.companiesOverview.filesTitle).replace('{source}', name)}
            description={t((d) => d.pages.companiesOverview.filesDescription)}
            actions={
                <PanelButton variant="outline" onClick={onClose}>
                    {t((d) => d.common.close)}
                </PanelButton>
            }
        >
            {failed ? (
                <EmptyState
                    icon={<CloudOff className="size-5" />}
                    title={t((d) => d.pages.companiesOverview.filesFailed)}
                />
            ) : found === null ? (
                <TableSkeleton rows={4} />
            ) : found.files.length === 0 ? (
                <EmptyState
                    icon={<History className="size-5" />}
                    title={t((d) => d.pages.companiesOverview.filesEmpty)}
                />
            ) : (
                <div className="space-y-3">
                    <ul className="divide-border divide-y">
                        {found.files.map((file) => (
                            <FileEntry
                                key={file.id}
                                file={file}
                                current={file.id === (source?.lastSuccess?.id ?? source?.latest.id)}
                            />
                        ))}
                    </ul>
                    <Pagination
                        page={found.page}
                        pageSize={found.perPage}
                        total={found.total}
                        onPageChange={(next) => {
                            // The page in hand is cleared as the next is asked for; a new source starts afresh
                            // anyway — the dialog is keyed by it.
                            setFound(null);
                            setFailed(false);
                            setPage(next);
                        }}
                        onPageSizeChange={null}
                        unit={t((d) => d.pages.companiesOverview.filesUnit)}
                    />
                </div>
            )}
        </PanelDialog>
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

/**
 * One kept file: what it is (its name, and whether the record rests on it now), what the publisher said of it and
 * what it gave, when it was imported — and its two copies side by side, as one pair of buttons: the original on
 * the publisher's site, our copy exactly as it was read. On a phone the pair takes the row's width, under it.
 */
function FileEntry({ file, current }: { file: CompanySourceRun; current: boolean }): JSX.Element {
    const { t, locale } = useTranslation();
    const words = t((d) => d.pages.companiesOverview);
    const name = file.resourceName ?? file.resourceId ?? '—';
    const original = originalUrl(file);
    const facts = [
        file.resourceModifiedAt === null
            ? null
            : words.publishedOn.replace('{when}', formatDate(file.resourceModifiedAt, locale)),
        file.bytes === null ? null : formatBytes(file.bytes, locale),
        words.rowsWritten.replace('{count}', formatNumber(file.rowsWritten, locale)),
    ].filter((fact) => fact !== null);

    return (
        <li className="flex flex-col gap-3 py-3 sm:flex-row sm:items-center sm:gap-4">
            <div className="flex min-w-0 flex-1 items-start gap-3">
                <span className="bg-muted text-muted-foreground grid size-9 shrink-0 place-items-center rounded-lg">
                    <FileText className="size-4" aria-hidden="true" />
                </span>
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                        <span className="min-w-0 font-mono text-xs font-semibold break-all">{name}</span>
                        {current ? <Pill tone="accent">{words.current}</Pill> : null}
                    </div>
                    <div className="note mt-0.5 tabular-nums">{facts.join(' · ')}</div>
                    <div className="note inline-flex items-center gap-1">
                        {words.importedLabel} <EventTime iso={file.finishedAt ?? file.startedAt} />
                    </div>
                </div>
            </div>
            <ActionGroup
                className="btn-group-fill shrink-0"
                actions={[
                    ...(original === null
                        ? []
                        : [
                              {
                                  key: 'original',
                                  label: words.original,
                                  icon: <ExternalLink className="size-3.5" aria-hidden="true" />,
                                  href: original,
                                  opens: 'tab' as const,
                              },
                          ]),
                    ...(file.hasEvidence
                        ? [
                              {
                                  key: 'copy',
                                  label: words.evidence,
                                  icon: <Download className="size-3.5" aria-hidden="true" />,
                                  href: evidenceDownloadUrl(file.id),
                                  opens: 'download' as const,
                              },
                          ]
                        : []),
                ]}
            />
        </li>
    );
}

/** How long a run took, as minutes and seconds; nothing for one still running. */
function duration(seconds: number | null): string | null {
    if (seconds === null) {
        return null;
    }

    const minutes = Math.floor(seconds / 60);
    const rest = seconds % 60;

    return minutes > 0 ? `${String(minutes)} min ${String(rest)} s` : `${String(rest)} s`;
}

/**
 * The address of the file a run read, on the publisher's site — only when it is a plain web address: it comes
 * from the publisher's catalogue, outside data, so anything else (a `javascript:` link) is never made a link.
 */
function originalUrl(run: CompanySourceRun): string | null {
    return run.resourceUrl !== null && /^https?:\/\//i.test(run.resourceUrl) ? run.resourceUrl : null;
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
            <RequirePermission permission="companies.view" message={t((d) => d.pages.companiesOverview.forbidden)}>
                <CompaniesOverviewBody />
            </RequirePermission>
        </Page>
    );
}
