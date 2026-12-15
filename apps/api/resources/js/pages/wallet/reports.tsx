import { Head, Link, router } from '@inertiajs/react';
import type { ChartConfiguration } from 'chart.js';
import {
    Activity,
    ArrowDownLeft,
    ArrowLeftRight,
    ArrowUpRight,
    CalendarRange,
    ChartColumn,
    ChartNoAxesColumn,
    ChartPie,
    ChevronLeft,
    ChevronRight,
    CircleHelp,
    Coins,
    ChevronDown,
    CopyCheck,
    Download,
    Hash,
    Landmark,
    Shapes,
    Tag as TagIcon,
    TrendingUp,
    TriangleAlert,
    Trophy,
    Users,
    WalletCards,
} from 'lucide-react';
import { useEffect, useMemo, useState, type JSX } from 'react';

import { apiRequest, apiRequestBinary } from '../../lib/http';
import { reportApiFailure } from '../../lib/apiErrors';
import { Chart } from '../../components/Chart';
import {
    Avatar,
    CellLabel,
    DataTable,
    EmptyState,
    Page,
    Panel,
    PanelButton,
    PanelSelect,
    Pill,
    Stat,
    StatGrid,
    Tabs,
} from '../../components/panel';
import Pagination from '../../components/Pagination';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '../../components/ui/dropdown-menu';
import { themeColor } from '../../lib/themeColor';
import { Skeleton } from '../../components/ui/skeleton';
import { useTranslation } from '../../i18n';
import { useAccountNames } from '../../hooks/useAccountNames';
import { useActiveSubjectId } from '../../hooks/useActiveSubjectId';
import { useRememberedState } from '../../hooks/useRememberedState';
import { formatCompact, formatDate, formatMinor, formatPercent } from '../../lib/format';
import { num, obj, str } from '../../lib/json';
import { monthDates, transactionsHref, type TransactionLink } from '../../lib/transactionLink';

interface BankRow {
    bankId: string | null;
    name: string | null;
    currencyCode: string;
    inMinor: number;
    outMinor: number;
}

/** One line of the breakdown panel — a tag, a party or a category — as the server ranked and measured it. */
interface BreakdownRow {
    key: string;
    label: string;
    totalMinor: number;
    note?: string;
    /** Its share of the whole, and its bar against the largest — decimals the server worked out. */
    share: string;
    bar: string;
}

/** One way of breaking the spending down, in one currency: the whole and its ranked rows. */
interface BreakdownSet {
    totalMinor: number;
    rows: Array<{
        key: string;
        name: string | null;
        count: number | null;
        totalMinor: number;
        share: string;
        bar: string;
    }>;
}

interface MonthRow {
    month: string;
    currencyCode: string;
    inMinor: number;
    outMinor: number;
    count: number;
    topCategory: string | null;
    netMinor: number;
    /** This month's spending against the period's largest month, as the server scaled it. */
    outBar: string;
}

interface LargestRow {
    id: string;
    bookedAt: string;
    counterparty: string | null;
    description: string | null;
    currencyCode: string;
    amountMinor: number;
}

interface Attention {
    unclassifiedCount: number;
    unclassifiedMinor: Array<{ currencyCode: string; totalMinor: number }>;
    duplicateGroups: number;
    totalCount: number;
    classifiedCount: number;
    /** The share of the period's movements somebody has said what they are — all of them in an empty period. */
    classifiedShare: string;
}

interface Totals {
    currencyCode: string;
    inMinor: number;
    outMinor: number;
    count: number;
    netMinor: number;
    /** How far each direction moved from the same length of time before, as a decimal; null with nothing then. */
    inChange: string | null;
    outChange: string | null;
    /** The share of the money in that was kept; null with none in. */
    keptShare: string | null;
    /** The share of the period's movements in this currency. */
    activityShare: string | null;
}

interface AccountRow {
    accountId: string;
    name: string | null;
    kind: string;
    heldAt: string | null;
    currencyCode: string;
    inMinor: number;
    outMinor: number;
}

interface Reports {
    years: number[];
    totals: Totals[];
    byBank: BankRow[];
    byAccount: AccountRow[];
    /** The spending by category, by tag and by party, per currency — ranked and measured by the server. */
    breakdowns: Array<{ currencyCode: string; category: BreakdownSet; tag: BreakdownSet; merchant: BreakdownSet }>;
    cashFlow: MonthRow[];
    largest: LargestRow[];
    attention: Attention;
    from: string;
    to: string;
}

function parseTotals(value: unknown): Totals[] {
    return (Array.isArray(value) ? value : []).map((entry): Totals => {
        const row = obj(entry);

        return {
            currencyCode: str(row, 'currency_code'),
            inMinor: num(row, 'in_minor'),
            outMinor: num(row, 'out_minor'),
            count: num(row, 'count'),
            netMinor: num(row, 'net_minor'),
            inChange: nullableText(row, 'in_change'),
            outChange: nullableText(row, 'out_change'),
            keptShare: nullableText(row, 'kept_share'),
            activityShare: nullableText(row, 'activity_share'),
        };
    });
}

/** A text field that may be null. */
function nullableText(row: Record<string, unknown>, key: string): string | null {
    const value = row[key];

    return typeof value === 'string' ? value : null;
}

function parseBreakdownSet(value: unknown): BreakdownSet {
    const set = obj(value);

    return {
        totalMinor: num(set, 'total_minor'),
        rows: (Array.isArray(set.rows) ? set.rows : []).map((entry) => {
            const row = obj(entry);

            return {
                key: str(row, 'key'),
                name: nullableText(row, 'name'),
                count: typeof row.count === 'number' ? row.count : null,
                totalMinor: num(row, 'total_minor'),
                share: str(row, 'share'),
                bar: str(row, 'bar'),
            };
        }),
    };
}

function parseReports(payload: unknown): Reports {
    const body = obj(payload);

    return {
        byBank: (Array.isArray(body.by_bank) ? body.by_bank : []).map((entry): BankRow => {
            const row = obj(entry);

            return {
                bankId: typeof row.bank_id === 'string' ? row.bank_id : null,
                name: typeof row.name === 'string' ? row.name : null,
                currencyCode: str(row, 'currency_code'),
                inMinor: num(row, 'in_minor'),
                outMinor: num(row, 'out_minor'),
            };
        }),
        cashFlow: (Array.isArray(body.cash_flow) ? body.cash_flow : []).map((entry): MonthRow => {
            const row = obj(entry);

            return {
                month: str(row, 'month'),
                currencyCode: str(row, 'currency_code'),
                inMinor: num(row, 'in_minor'),
                outMinor: num(row, 'out_minor'),
                count: num(row, 'count'),
                topCategory: typeof row.top_category === 'string' ? row.top_category : null,
                netMinor: num(row, 'net_minor'),
                outBar: str(row, 'out_bar'),
            };
        }),
        years: (Array.isArray(body.years) ? body.years : []).filter((year): year is number => typeof year === 'number'),
        totals: parseTotals(body.totals),
        breakdowns: (Array.isArray(body.breakdowns) ? body.breakdowns : []).map((entry) => {
            const row = obj(entry);

            return {
                currencyCode: str(row, 'currency_code'),
                category: parseBreakdownSet(row.category),
                tag: parseBreakdownSet(row.tag),
                merchant: parseBreakdownSet(row.merchant),
            };
        }),
        byAccount: (Array.isArray(body.by_account) ? body.by_account : []).map((entry): AccountRow => {
            const row = obj(entry);

            return {
                accountId: str(row, 'account_id'),
                name: typeof row.name === 'string' ? row.name : null,
                kind: str(row, 'kind'),
                heldAt: typeof row.held_at === 'string' ? row.held_at : null,
                currencyCode: str(row, 'currency_code'),
                inMinor: num(row, 'in_minor'),
                outMinor: num(row, 'out_minor'),
            };
        }),
        largest: (Array.isArray(body.largest) ? body.largest : []).map((entry): LargestRow => {
            const row = obj(entry);

            return {
                id: str(row, 'id'),
                bookedAt: str(row, 'booked_at'),
                counterparty: typeof row.counterparty === 'string' ? row.counterparty : null,
                description: typeof row.description === 'string' ? row.description : null,
                currencyCode: str(row, 'currency_code'),
                amountMinor: num(row, 'amount_minor'),
            };
        }),
        attention: ((): Attention => {
            const row = obj(body.attention);

            return {
                unclassifiedCount: num(row, 'unclassified_count'),
                unclassifiedMinor: (Array.isArray(row.unclassified_minor) ? row.unclassified_minor : []).map(
                    (entry) => {
                        const total = obj(entry);

                        return {
                            currencyCode: str(total, 'currency_code'),
                            totalMinor: num(total, 'total_minor'),
                        };
                    },
                ),
                duplicateGroups: num(row, 'duplicate_groups'),
                totalCount: num(row, 'total_count'),
                classifiedCount: num(row, 'classified_count'),
                classifiedShare: str(row, 'classified_share'),
            };
        })(),
        from: str(body, 'from'),
        to: str(body, 'to'),
    };
}

/** The month's spending pace in one currency, all worked out by the server. */
interface MonthPace {
    currencyCode: string;
    outMinor: number;
    avgOutMinor: number;
    projectedOutMinor: number;
    biggestDay: string | null;
    biggestOutMinor: number;
}

/** Money in and out on one day. */
interface MonthDay {
    day: string;
    inMinor: number;
    outMinor: number;
}

/** A currency's day-by-day money in and out across the month. */
interface MonthDailySet {
    currencyCode: string;
    days: MonthDay[];
}

/** The month's spending broken three ways, exactly as the year report's breakdown reads it. */
interface MonthBreakdown {
    currencyCode: string;
    category: BreakdownSet;
    tag: BreakdownSet;
    merchant: BreakdownSet;
}

/** Every payer ranked, in one currency — "where it came from". */
interface IncomeSet extends BreakdownSet {
    currencyCode: string;
}

/** One month read whole, as {@see \Kern\TaxRomania\Wallet\Queries\WalletReports::month()} returns it. */
interface MonthReport {
    month: string;
    inProgress: boolean;
    daysInMonth: number;
    daysElapsed: number;
    summary: Totals[];
    breakdowns: MonthBreakdown[];
    income: IncomeSet[];
    pace: MonthPace[];
    daily: MonthDailySet[];
}

/** One party in the month's table — a row of one page of {@see WalletReports::monthPayees()}. */
interface MonthPayee {
    key: string;
    name: string | null;
    count: number;
    totalMinor: number;
    share: string;
    bar: string;
    lastAt: string;
    category: string | null;
    tags: string[];
}

/** One page of the month's payees, paged in the database. */
interface MonthPayees {
    total: number;
    grandMinor: number;
    perPage: number;
    page: number;
    rows: MonthPayee[];
}

function parseMonth(payload: unknown): MonthReport {
    const body = obj(payload);

    return {
        month: str(body, 'month'),
        inProgress: body.in_progress === true,
        daysInMonth: num(body, 'days_in_month'),
        daysElapsed: num(body, 'days_elapsed'),
        summary: parseTotals(body.summary),
        breakdowns: (Array.isArray(body.breakdowns) ? body.breakdowns : []).map((entry): MonthBreakdown => {
            const row = obj(entry);

            return {
                currencyCode: str(row, 'currency_code'),
                category: parseBreakdownSet(row.category),
                tag: parseBreakdownSet(row.tag),
                merchant: parseBreakdownSet(row.merchant),
            };
        }),
        income: (Array.isArray(body.income) ? body.income : []).map((entry): IncomeSet => {
            const set = parseBreakdownSet(entry);

            return { currencyCode: str(obj(entry), 'currency_code'), totalMinor: set.totalMinor, rows: set.rows };
        }),
        pace: (Array.isArray(body.pace) ? body.pace : []).map((entry): MonthPace => {
            const row = obj(entry);

            return {
                currencyCode: str(row, 'currency_code'),
                outMinor: num(row, 'out_minor'),
                avgOutMinor: num(row, 'avg_out_minor'),
                projectedOutMinor: num(row, 'projected_out_minor'),
                biggestDay: nullableText(row, 'biggest_day'),
                biggestOutMinor: num(row, 'biggest_out_minor'),
            };
        }),
        daily: (Array.isArray(body.daily) ? body.daily : []).map((entry): MonthDailySet => {
            const set = obj(entry);

            return {
                currencyCode: str(set, 'currency_code'),
                days: (Array.isArray(set.days) ? set.days : []).map((value) => {
                    const row = obj(value);

                    return { day: str(row, 'day'), inMinor: num(row, 'in_minor'), outMinor: num(row, 'out_minor') };
                }),
            };
        }),
    };
}

function parseMonthPayees(payload: unknown): MonthPayees {
    const body = obj(payload);

    return {
        total: num(body, 'total'),
        grandMinor: num(body, 'grand_minor'),
        perPage: num(body, 'per_page'),
        page: num(body, 'page'),
        rows: (Array.isArray(body.rows) ? body.rows : []).map((entry): MonthPayee => {
            const row = obj(entry);

            return {
                key: str(row, 'key'),
                name: nullableText(row, 'name'),
                count: num(row, 'count'),
                totalMinor: num(row, 'total_minor'),
                share: str(row, 'share'),
                bar: str(row, 'bar'),
                lastAt: str(row, 'last_at'),
                category: nullableText(row, 'category'),
                tags: (Array.isArray(row.tags) ? row.tags : []).filter((tag): tag is string => typeof tag === 'string'),
            };
        }),
    };
}

/**
 * The period the report covers, as a year rather than two dates.
 *
 * A report is read a year at a time — that is the unit a return is filed in, and the unit every
 * panel below groups by. Two free dates could express it, but made the common case a pair of
 * decisions and the uncommon case no easier.
 */
function periodRange(period: string): { from: string; to: string } {
    if (period === '12m') {
        const now = new Date();
        const start = new Date(now);

        start.setMonth(start.getMonth() - 11);
        start.setDate(1);

        return { from: start.toISOString().slice(0, 10), to: now.toISOString().slice(0, 10) };
    }

    return { from: `${period}-01-01`, to: `${period}-12-31` };
}

/**
 * A year of transactions, read three ways.
 *
 * ## Why every figure names its currency
 *
 * Because 100 EUR and 100 RON are not 200 of anything. The dashboard converts for display, with the
 * rate and its date beside the figure; a report adds nothing it cannot add honestly, so each row is
 * one currency.
 *
 * ## Not a tax calculation
 *
 * Tags are a person's own labels and categories are what they said their money was. What is owed
 * comes from the tax engine's versioned rules against approved sources — this screen says so, in the
 * panel that could most easily be mistaken for it.
 */
export default function WalletReports(): JSX.Element {
    const { t, locale } = useTranslation();
    const accountNames = useAccountNames();
    const subjectId = useActiveSubjectId();

    const [reports, setReports] = useState<Reports | null>(null);
    const [failed, setFailed] = useState(false);
    /** A year, or `12m`. Remembered per taxpayer: whoever reads 2025 is still reading it tomorrow. */
    const [period, setPeriod] = useRememberedState<string>('wallet.reports.period', String(new Date().getFullYear()), {
        perSubject: true,
        isValid: (value: string) => value === '12m' || /^\d{4}$/.test(value),
    });
    const { from, to } = periodRange(period);
    /** Which currency the headline figures speak in, when the period holds more than one. */
    const [selected, setSelected] = useState('');
    /** Which question each tabbed panel is answering. Not remembered: they are ways of reading one
        screen, and a tab chosen a month ago is not a preference, it is a stale answer. */
    const [flowMode, setFlowMode] = useState<'all' | 'net'>('all');
    const [breakdownView, setBreakdownView] = useState<'category' | 'tag' | 'merchant'>('category');
    const [movementView, setMovementView] = useState<'bank' | 'currency' | 'account'>('bank');
    const [tableView, setTableView] = useState<'months' | 'largest'>('months');
    /**
     * The month drilled into, or `''` for the year report. Remembered per taxpayer like the year, so
     * returning to the screen opens where it was last left; a `YYYY-MM` the screen itself always
     * writes, never free input, but validated anyway so a tampered store cannot reach the fetch.
     */
    const [month, setMonth] = useRememberedState<string>('wallet.reports.month', '', {
        perSubject: true,
        isValid: (value: string) => value === '' || /^\d{4}-\d{2}$/.test(value),
    });
    // Kept with the month they belong to, so switching months shows a skeleton until the new one
    // arrives rather than the last one's figures, without a synchronous reset inside the effect.
    const [monthReport, setMonthReport] = useState<{ month: string; data: MonthReport } | null>(null);
    const [monthFailed, setMonthFailed] = useState<string | null>(null);

    useEffect(() => {
        if (subjectId === null) {
            return;
        }

        let active = true;
        const params = new URLSearchParams({ from, to });
        const query = params.toString();

        apiRequest(
            `/v1/subjects/${encodeURIComponent(subjectId)}/wallet/reports${query === '' ? '' : `?${query}`}`,
        ).then(
            (text: string) => {
                if (active) {
                    setReports(parseReports(JSON.parse(text)));
                    setFailed(false);
                }
            },
            () => {
                if (active) {
                    setFailed(true);
                }
            },
        );

        return () => {
            active = false;
        };
    }, [subjectId, from, to]);

    // The drilled-into month, fetched only while one is open, so the year report costs nothing extra
    // for a reader who never opens a month. Cleared first, so a slow month cannot show the one before.
    useEffect(() => {
        if (subjectId === null || month === '') {
            return;
        }

        let active = true;

        apiRequest(
            `/v1/subjects/${encodeURIComponent(subjectId)}/wallet/reports/month?month=${encodeURIComponent(month)}`,
        ).then(
            (text: string) => {
                if (active) {
                    setMonthReport({ month, data: parseMonth(JSON.parse(text)) });
                    setMonthFailed(null);
                }
            },
            () => {
                if (active) {
                    setMonthFailed(month);
                }
            },
        );

        return () => {
            active = false;
        };
    }, [subjectId, month]);

    /**
     * One currency at a time, chosen rather than merged.
     *
     * Every figure here is per currency, because 100 EUR and 100 RON are not 200 of anything. The
     * screen leads with single numbers, so it picks the currency the period holds most movements in
     * and offers the rest beside the period — which is the only honest way to show one headline
     * figure without inventing a conversion nobody asked for.
     */
    const currencies = [...new Set((reports?.totals ?? []).map((row) => row.currencyCode))];
    const currency = currencies.includes(selected) ? selected : (currencies[0] ?? '');

    const totals = reports?.totals.find((row) => row.currencyCode === currency) ?? null;
    /*
     * Memoised, like the three lists below it, and for a reason that is not performance.
     *
     * `Chart` hands the configuration to Chart.js and rebuilds the canvas when it changes identity.
     * These lists feed those configurations, so a plain `filter()` in the render body made a new
     * array on every render — and every state change on this page, a tab among them, destroyed both
     * charts and played their load animation again. The deps are the data and the choices that
     * reshape it; nothing here depends on which tab a table is showing.
     */
    const months = useMemo(
        () => (reports?.cashFlow ?? []).filter((row) => row.currencyCode === currency),
        [reports, currency],
    );

    /** `2026-03` as the month's own name, in the reader's language. */
    const monthLabel = (month: string): string =>
        new Date(`${month}-01T00:00:00Z`).toLocaleDateString(locale, { month: 'short', timeZone: 'UTC' });

    const categoryLabel = (code: string): string => t((d) => d.pages.walletTransactions.categories[code] ?? code);

    const money = (minor: number): string => formatMinor(minor, currency, locale);

    /**
     * The same amount shortened — "933,9 K" — for the places a reader glances rather than reads.
     *
     * A report is read at a glance and a full figure is eleven characters of which three matter, so
     * the ring's hole, the ranked list and the month cards carry the short form. The exact value
     * goes in `title` on every one of them, which is the bargain `formatCompact` is documented to
     * require: nothing here is a figure anybody pays, and nothing here hides one either.
     */
    const short = (minor: number, code: string = currency): string => `${formatCompact(minor / 100, locale)} ${code}`;

    /** The same pair as a cell: short enough to scan, exact on hover. */
    const figure = (minor: number, code: string = currency): JSX.Element => (
        <span title={formatMinor(minor, code, locale)}>{short(minor, code)}</span>
    );

    /**
     * One panel of the report as a file.
     *
     * Fetched as bytes rather than parsed: the server builds the CSV from the same query the screen
     * reads, so the file is a copy of the report and not a second answer assembled in the browser
     * from whatever happens to be rendered. The period in the name is the period on screen.
     */
    const exportCsv = async (part: 'months' | 'breakdown' | 'movement' | 'largest'): Promise<void> => {
        if (subjectId === null) {
            return;
        }

        try {
            const blob = await apiRequestBinary(
                `/v1/subjects/${encodeURIComponent(subjectId)}/wallet/reports/export` +
                    `?from=${encodeURIComponent(from)}&to=${encodeURIComponent(to)}&part=${part}`,
            );
            const url = URL.createObjectURL(blob);
            const link = window.document.createElement('a');

            link.href = url;
            link.download = `kern-wallet-${from}-${to}-${part}.csv`;
            link.click();

            window.setTimeout(() => {
                URL.revokeObjectURL(url);
            }, 0);
        } catch (cause: unknown) {
            reportApiFailure(cause, t);
        }
    };

    const moneyIn = totals?.inMinor ?? 0;
    const moneyOut = totals?.outMinor ?? 0;
    const moneyNet = totals?.netMinor ?? 0;
    const clean = reports?.attention.classifiedCount ?? 0;
    const completeness = reports === null ? '' : formatPercent(Number(reports.attention.classifiedShare), locale, 0);

    /** The ranked list behind the breakdown donut, in whichever terms the tab asks for — as the server ranked it. */
    const breakdownSet = useMemo(
        () => reports?.breakdowns.find((row) => row.currencyCode === currency)?.[breakdownView] ?? null,
        [reports, currency, breakdownView],
    );
    const breakdown = useMemo<BreakdownRow[]>(
        () =>
            (breakdownSet?.rows ?? []).map((row) => ({
                key: row.key,
                label:
                    breakdownView === 'category'
                        ? t((d) => d.pages.walletTransactions.categories[row.key] ?? row.key)
                        : breakdownView === 'tag'
                          ? row.name === null || row.name === ''
                              ? t((d) => d.pages.walletReports.untagged)
                              : row.name
                          : (row.name ?? t((d) => d.pages.walletReports.noCounterparty)),
                totalMinor: row.totalMinor,
                ...(row.count === null ? {} : { note: String(row.count) }),
                share: row.share,
                bar: row.bar,
            })),
        [breakdownSet, breakdownView, t],
    );
    const breakdownTotal = breakdownSet?.totalMinor ?? 0;

    /** The movement table, in whichever terms its tab asks for. */
    const movement = useMemo<
        Array<{
            key: string;
            label: string;
            currencyCode: string;
            inMinor: number;
            outMinor: number;
        }>
    >(() => {
        if (reports === null) {
            return [];
        }

        if (movementView === 'account') {
            return reports.byAccount.map((row) => ({
                key: row.accountId,
                label: accountNames.name({
                    kind: row.kind,
                    displayName: row.name ?? '',
                    heldAt: row.heldAt,
                    currencyCode: row.currencyCode,
                }),
                currencyCode: row.currencyCode,
                inMinor: row.inMinor,
                outMinor: row.outMinor,
            }));
        }

        if (movementView === 'currency') {
            return reports.totals.map((row) => ({
                key: row.currencyCode,
                label: row.currencyCode,
                currencyCode: row.currencyCode,
                inMinor: row.inMinor,
                outMinor: row.outMinor,
            }));
        }

        return reports.byBank.map((row) => ({
            key: `${row.bankId ?? 'none'}-${row.currencyCode}`,
            label: row.name ?? t((d) => d.pages.walletReports.noBank),
            currencyCode: row.currencyCode,
            inMinor: row.inMinor,
            outMinor: row.outMinor,
        }));
    }, [reports, movementView, t, accountNames]);

    /**
     * The five biggest payments and the five biggest receipts in the currency chosen above, in one table.
     *
     * Ordered by size regardless of direction, because the question the panel answers — what was
     * large enough to move the totals — does not care which way the money went. The sign says that,
     * and it says it in the one place a reader is already looking.
     */
    const largest = (reports?.largest ?? []).filter((row) => row.currencyCode === currency);

    /**
     * The year's shape. Two modes, because they answer different questions: the pair of bars says
     * how much moved, the single line says whether the month kept any of it.
     *
     * Rebuilt only when its inputs change — Chart.js is handed this object and keeps it, so a new
     * one on every render would tear the canvas down and redraw it on every keystroke elsewhere.
     */
    const flowConfig = useMemo<ChartConfiguration>(() => {
        const labels = months.map((row) =>
            new Date(`${row.month}-01T00:00:00Z`).toLocaleDateString(locale, {
                month: 'short',
                timeZone: 'UTC',
            }),
        );
        const grid = themeColor('--border');
        const ink = themeColor('--muted-foreground');
        const line = {
            tension: 0.35,
            pointRadius: 2.5,
            pointHoverRadius: 4,
            borderWidth: 2,
        };

        return {
            type: 'line',
            data: {
                labels,
                datasets:
                    flowMode === 'net'
                        ? [
                              {
                                  label: t((d) => d.pages.walletReports.net),
                                  data: months.map((row) => row.netMinor / 100),
                                  borderColor: themeColor('--info'),
                                  backgroundColor: themeColor('--info', 0.12),
                                  // Filled only in this mode: one line over a baseline reads as an
                                  // area, two filled ones read as a stack, which these are not.
                                  fill: true,
                                  ...line,
                              },
                          ]
                        : [
                              // Blue against grey rather than the green and red the amounts use in a
                              // table. There a colour marks one figure's sign; here the two lines are
                              // being compared, and a red line reads as the alarming one rather than
                              // as the other one — which is wrong for a month where spending is
                              // simply lower than income.
                              {
                                  label: t((d) => d.pages.walletReports.moneyIn),
                                  data: months.map((row) => row.inMinor / 100),
                                  borderColor: themeColor('--info'),
                                  backgroundColor: themeColor('--info', 0.08),
                                  fill: false,
                                  ...line,
                              },
                              {
                                  label: t((d) => d.pages.walletReports.moneyOut),
                                  data: months.map((row) => row.outMinor / 100),
                                  borderColor: themeColor('--muted-foreground'),
                                  backgroundColor: themeColor('--muted-foreground', 0.08),
                                  fill: false,
                                  ...line,
                              },
                          ],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                // One tooltip for the whole month rather than one per line, so the two figures are
                // read against each other — which is the only reason they share an axis.
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: {
                        position: 'top',
                        align: 'end',
                        labels: {
                            boxWidth: 8,
                            boxHeight: 8,
                            usePointStyle: true,
                            color: ink,
                            font: { size: 10, weight: 600 },
                        },
                    },
                    tooltip: {
                        callbacks: {
                            label: (item) =>
                                `${item.dataset.label ?? ''}: ${formatMinor(Math.round((item.parsed.y ?? 0) * 100), currency, locale)}`,
                        },
                    },
                },
                scales: {
                    x: { grid: { display: false }, ticks: { color: ink, font: { size: 10 } } },
                    y: {
                        beginAtZero: true,
                        border: { display: false },
                        grid: { color: grid },
                        ticks: {
                            color: ink,
                            font: { size: 10 },
                            // Shortened by the app's own helper rather than a rule of this chart's
                            // own: a year of axis labels at full precision is a column of digits
                            // nobody reads, and `12,3 K` here should read like `12,3 K` anywhere.
                            callback: (value) =>
                                formatCompact(typeof value === 'number' ? value : Number(value), locale),
                        },
                    },
                },
            },
        };
    }, [months, flowMode, currency, locale, t]);

    /** A ring, not a pie: the hole carries the total, which is the figure the slices are shares of. */
    const donut = (values: number[], colors: string[]): ChartConfiguration<'doughnut'> => ({
        type: 'doughnut',
        data: { labels: [], datasets: [{ data: values, backgroundColor: colors, borderWidth: 0 }] },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            cutout: '72%',
            plugins: { legend: { display: false }, tooltip: { enabled: false } },
        },
    });

    const breakdownConfig = useMemo<ChartConfiguration>(
        () =>
            donut(
                breakdown.slice(0, 6).map((row) => Number(row.share)),
                [
                    themeColor('--info', 0.9),
                    themeColor('--info', 0.7),
                    themeColor('--info', 0.5),
                    themeColor('--info', 0.35),
                    themeColor('--info', 0.22),
                    themeColor('--muted-foreground', 0.25),
                ],
            ),
        [breakdown],
    );

    const qualityConfig = useMemo<ChartConfiguration>(
        () =>
            donut(
                [clean, reports?.attention.unclassifiedCount ?? 0],
                [themeColor('--success', 0.8), themeColor('--border')],
            ),
        [clean, reports],
    );

    const currencyConfig = useMemo<ChartConfiguration>(
        () =>
            donut(
                (reports?.totals ?? []).map((row) => row.count),
                [
                    themeColor('--info', 0.85),
                    themeColor('--info', 0.5),
                    themeColor('--info', 0.25),
                    themeColor('--border'),
                ],
            ),
        [reports],
    );

    if (subjectId === null) {
        return (
            <>
                <Page title={t((d) => d.pages.walletReports.title)}>
                    <Panel title={t((d) => d.pages.walletReports.title)}>
                        <p className="note">{t((d) => d.pages.wallet.noSubject)}</p>
                    </Panel>
                </Page>
            </>
        );
    }

    // A month drilled into is a different question — where did this month's money come from and go —
    // so it is a different screen, not the year's panels with a shorter range. The year keeps loading
    // behind it, so stepping back is instant.
    if (month !== '') {
        return (
            <MonthView
                subjectId={subjectId}
                month={month}
                report={monthReport?.month === month ? monthReport.data : null}
                failed={monthFailed === month}
                onBack={() => {
                    setMonth('');
                }}
            />
        );
    }

    return (
        <>
            <Head title={t((d) => d.pages.walletReports.title)} />
            <Page title={t((d) => d.pages.walletReports.title)} lede={t((d) => d.pages.walletReports.description)}>
                {/*
                 * One line of controls, then the dates under them.
                 *
                 * On a phone the period reads as a caption of the year that was chosen, so it takes
                 * the second line whole and the export button comes up beside the select — the shape
                 * every other screen's head has. From `sm` the three sit on one line again, the
                 * dates after the controls and the button against the far edge.
                 */}
                <div className="flex flex-wrap items-center gap-x-2 gap-y-2">
                    <div className="flex flex-wrap items-center gap-2">
                        {/* The years this taxpayer has records in, newest first, rather than the last
                            four — which was a menu of empty reports for one person and a menu missing
                            a decade for another. */}
                        <PanelSelect
                            className="select-compact"
                            value={period}
                            onValueChange={setPeriod}
                            // One calendar on the control, not one per year: the mark says what this
                            // chooses, and repeating it down the menu distinguished nothing.
                            icon={<CalendarRange className="size-3.5" aria-hidden="true" />}
                            options={[
                                ...(reports?.years ?? []).map((year) => ({
                                    value: String(year),
                                    label: String(year),
                                })),
                                { value: '12m', label: t((d) => d.pages.walletReports.lastTwelve) },
                            ]}
                        />
                        {currencies.length < 2 ? null : (
                            <Tabs
                                value={currency}
                                onChange={setSelected}
                                options={currencies.map((code) => ({ value: code, label: code }))}
                            />
                        )}
                    </div>
                    <span className="note order-3 basis-full sm:order-2 sm:basis-auto">
                        {reports === null
                            ? ''
                            : `${formatDate(reports.from, locale)} – ${formatDate(reports.to, locale)}`}
                    </span>
                    {/* A menu, not four buttons: the four panels have four readers, and a row of
                        downloads where only one is ever wanted is four controls to read before
                        clicking one. Disabled until the report has loaded — there is nothing to
                        write a file from before that. */}
                    <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                            <PanelButton inline className="order-2 ml-auto sm:order-3" disabled={reports === null}>
                                <Download className="size-3.5" aria-hidden="true" />
                                {t((d) => d.pages.walletReports.exportReport)}
                                <ChevronDown className="size-3.5" aria-hidden="true" />
                            </PanelButton>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end" className="w-56">
                            <DropdownMenuItem
                                onClick={() => {
                                    void exportCsv('months');
                                }}
                            >
                                <CalendarRange className="size-3.5" aria-hidden="true" />
                                {t((d) => d.pages.walletReports.exportMonths)}
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                onClick={() => {
                                    void exportCsv('breakdown');
                                }}
                            >
                                <ChartColumn className="size-3.5" aria-hidden="true" />
                                {t((d) => d.pages.walletReports.exportBreakdown)}
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                onClick={() => {
                                    void exportCsv('movement');
                                }}
                            >
                                <ArrowLeftRight className="size-3.5" aria-hidden="true" />
                                {t((d) => d.pages.walletReports.exportMovement)}
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                onClick={() => {
                                    void exportCsv('largest');
                                }}
                            >
                                <Trophy className="size-3.5" aria-hidden="true" />
                                {t((d) => d.pages.walletReports.exportLargest)}
                            </DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                </div>

                {failed ? <p className="note">{t((d) => d.pages.walletReports.loadFailed)}</p> : null}

                {reports === null && !failed ? (
                    <div className="space-y-4">
                        <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                            {[0, 1, 2, 3].map((index) => (
                                <Skeleton key={index} className="tile h-24 w-full" />
                            ))}
                        </div>
                        <Skeleton className="tile h-80 w-full" />
                    </div>
                ) : null}

                {reports === null ? null : (
                    <>
                        {/* What the period came to, before any breakdown of it. */}
                        {/* The four figures the panels below are breakdowns of, in the tile the
                            account, users and logs screens already use. */}
                        <StatGrid>
                            <Stat
                                label={t((d) => d.pages.walletReports.moneyIn)}
                                value={figure(moneyIn)}
                                tone="success"
                                icon={<ArrowDownLeft className="size-3.5" aria-hidden="true" />}
                                sub={
                                    <Change
                                        change={totals?.inChange ?? null}
                                        note={t((d) => d.pages.walletReports.versusPrevious)}
                                    />
                                }
                            />
                            <Stat
                                label={t((d) => d.pages.walletReports.moneyOut)}
                                value={figure(-moneyOut)}
                                tone="destructive"
                                icon={<ArrowUpRight className="size-3.5" aria-hidden="true" />}
                                sub={
                                    <Change
                                        change={totals?.outChange ?? null}
                                        note={t((d) => d.pages.walletReports.versusPrevious)}
                                        /* Spending more than before is not good news, so the colour
                                           of the arrow is inverted here. */
                                        invert
                                    />
                                }
                            />
                            <Stat
                                label={t((d) => d.pages.walletReports.net)}
                                value={figure(moneyNet)}
                                tone="accent"
                                icon={<Activity className="size-3.5" aria-hidden="true" />}
                                sub={
                                    totals === null || totals.keptShare === null
                                        ? undefined
                                        : t((d) => d.pages.walletReports.retained).replace(
                                              '{percent}',
                                              formatPercent(Number(totals.keptShare), locale, 0),
                                          )
                                }
                            />
                            <Stat
                                label={t((d) => d.pages.walletReports.transactions)}
                                value={String(totals?.count ?? 0)}
                                icon={<ArrowLeftRight className="size-3.5" aria-hidden="true" />}
                                sub={
                                    reports.attention.unclassifiedCount === 0
                                        ? undefined
                                        : t((d) => d.pages.walletReports.needAttention).replace(
                                              '{count}',
                                              String(reports.attention.unclassifiedCount),
                                          )
                                }
                            />
                        </StatGrid>

                        <section className="report-split grid gap-4">
                            <Panel
                                title={t((d) => d.pages.walletReports.cashFlow)}
                                description={t((d) => d.pages.walletReports.cashFlowHint)}
                                icon={<TrendingUp className="size-4" aria-hidden="true" />}
                                aside={
                                    <Tabs
                                        value={flowMode}
                                        onChange={setFlowMode}
                                        options={[
                                            {
                                                value: 'all',
                                                label: t((d) => d.pages.walletReports.flowBoth),
                                                icon: <ArrowLeftRight className="size-3" aria-hidden="true" />,
                                            },
                                            {
                                                value: 'net',
                                                label: t((d) => d.pages.walletReports.flowNet),
                                                icon: <Activity className="size-3" aria-hidden="true" />,
                                            },
                                        ]}
                                    />
                                }
                            >
                                {months.length === 0 ? (
                                    <EmptyState
                                        icon={<ChartNoAxesColumn className="size-5" />}
                                        title={t((d) => d.pages.walletReports.empty)}
                                    />
                                ) : (
                                    <div className="chart-tall">
                                        <Chart config={flowConfig} label={t((d) => d.pages.walletReports.cashFlow)} />
                                    </div>
                                )}
                            </Panel>

                            <Panel
                                title={t((d) => d.pages.walletReports.composition)}
                                description={t((d) => d.pages.walletReports.compositionHint)}
                                icon={<ChartPie className="size-4" aria-hidden="true" />}
                            >
                                <div className="grid gap-3 sm:grid-cols-3 xl:grid-cols-1">
                                    <DonutTile
                                        config={breakdownConfig}
                                        centre={breakdown.length === 0 ? '—' : '100%'}
                                        centreNote={t((d) => d.pages.walletReports.spend)}
                                        label={t((d) => d.pages.walletReports.topCategory)}
                                        value={breakdown[0]?.label ?? '—'}
                                        note={
                                            breakdown[0] === undefined
                                                ? ''
                                                : `${short(breakdown[0].totalMinor)} · ${formatPercent(Number(breakdown[0].share), locale, 0)}`
                                        }
                                    />
                                    <DonutTile
                                        config={currencyConfig}
                                        centre={String(currencies.length)}
                                        centreNote={t((d) => d.pages.walletReports.currencies)}
                                        label={t((d) => d.pages.walletReports.mainCurrency)}
                                        value={currency}
                                        note={
                                            totals === null || totals.activityShare === null
                                                ? ''
                                                : `${formatPercent(Number(totals.activityShare), locale, 0)} ${t((d) => d.pages.walletReports.ofActivity)}`
                                        }
                                    />
                                    <DonutTile
                                        config={qualityConfig}
                                        centre={completeness}
                                        centreNote={t((d) => d.pages.walletReports.clean)}
                                        label={t((d) => d.pages.walletReports.dataQuality)}
                                        value={t((d) => d.pages.walletReports.cleanCount).replace(
                                            '{count}',
                                            String(clean),
                                        )}
                                        note={t((d) => d.pages.walletReports.reviewCount).replace(
                                            '{count}',
                                            String(reports.attention.unclassifiedCount),
                                        )}
                                    />
                                </div>
                            </Panel>
                        </section>

                        {/* Two readings of the same year, in one card: how each month went, and
                            which individual movements were large enough to explain it. They were two
                            panels saying "here is the year" twice, one under the other. */}
                        <Panel
                            title={t((d) =>
                                tableView === 'months'
                                    ? d.pages.walletReports.yearByMonth
                                    : d.pages.walletReports.largest,
                            )}
                            description={t((d) =>
                                tableView === 'months'
                                    ? d.pages.walletReports.yearByMonthHint
                                    : d.pages.walletReports.largestHint,
                            )}
                            icon={
                                tableView === 'months' ? (
                                    <CalendarRange className="size-4" aria-hidden="true" />
                                ) : (
                                    <Trophy className="size-4" aria-hidden="true" />
                                )
                            }
                            flush
                            aside={
                                <div className="flex flex-wrap items-center gap-2">
                                    <Tabs
                                        value={tableView}
                                        onChange={setTableView}
                                        options={[
                                            {
                                                value: 'months',
                                                label: t((d) => d.pages.walletReports.tabMonths),
                                                icon: <CalendarRange className="size-3" aria-hidden="true" />,
                                            },
                                            {
                                                value: 'largest',
                                                label: t((d) => d.pages.walletReports.tabLargest),
                                                icon: <Trophy className="size-3" aria-hidden="true" />,
                                            },
                                        ]}
                                    />
                                </div>
                            }
                        >
                            {tableView === 'months' ? (
                                months.length === 0 ? (
                                    <EmptyState
                                        icon={<ChartNoAxesColumn className="size-5" />}
                                        title={t((d) => d.pages.walletReports.empty)}
                                    />
                                ) : (
                                    <DataTable
                                        stacked
                                        head={
                                            <>
                                                <th>{t((d) => d.pages.walletReports.month)}</th>
                                                <th className="col-figure">
                                                    {t((d) => d.pages.walletReports.moneyIn)}
                                                </th>
                                                <th className="col-figure">
                                                    {t((d) => d.pages.walletReports.moneyOut)}
                                                </th>
                                                <th className="col-figure">{t((d) => d.pages.walletReports.net)}</th>
                                                <th className="col-figure">{t((d) => d.pages.walletReports.colTxs)}</th>
                                                <th>{t((d) => d.pages.walletReports.colTop)}</th>
                                                <th>{t((d) => d.pages.walletReports.monthlySpend)}</th>
                                            </>
                                        }
                                    >
                                        {months.map((row) => {
                                            const net = row.netMinor;

                                            return (
                                                <tr key={row.month}>
                                                    <td className="col-primary font-semibold">
                                                        <button
                                                            type="button"
                                                            className="hover:text-info underline-offset-4 hover:underline"
                                                            onClick={() => {
                                                                setMonth(row.month);
                                                            }}
                                                            title={t((d) => d.pages.walletReports.openMonth).replace(
                                                                '{month}',
                                                                monthLabel(row.month),
                                                            )}
                                                        >
                                                            {monthLabel(row.month)}
                                                        </button>
                                                    </td>
                                                    <td className="col-figure is-in">
                                                        <CellLabel
                                                            icon={
                                                                <ArrowDownLeft
                                                                    className="size-3.5"
                                                                    aria-hidden="true"
                                                                />
                                                            }
                                                        >
                                                            {t((d) => d.pages.walletReports.moneyIn)}
                                                        </CellLabel>
                                                        {figure(row.inMinor)}
                                                    </td>
                                                    <td className="col-figure is-out">
                                                        <CellLabel
                                                            icon={
                                                                <ArrowUpRight className="size-3.5" aria-hidden="true" />
                                                            }
                                                        >
                                                            {t((d) => d.pages.walletReports.moneyOut)}
                                                        </CellLabel>
                                                        {figure(-row.outMinor)}
                                                    </td>
                                                    {/* `.col-end` only exists in the stacked layout, so
                                                        this stays the fourth column on a wide screen and
                                                        is pinned to the card's corner on a phone — where
                                                        every other table on this screen puts the one
                                                        value that answers the row. Short, which the corner's
                                                        80px requires and the rest of this page does anyway;
                                                        the exact figure is the `title` and, below, the two
                                                        lines it is the difference of. */}
                                                    <td
                                                        className={`col-end col-figure font-semibold ${net < 0 ? 'is-out' : 'is-in'}`}
                                                        title={money(net)}
                                                    >
                                                        {short(net)}
                                                    </td>
                                                    <td className="col-figure">
                                                        <CellLabel
                                                            icon={<Hash className="size-3.5" aria-hidden="true" />}
                                                        >
                                                            {t((d) => d.pages.walletReports.colTxs)}
                                                        </CellLabel>
                                                        <TransactionsCount
                                                            count={row.count}
                                                            link={{ ...monthDates(row.month), currency }}
                                                        />
                                                    </td>
                                                    <td>
                                                        <CellLabel
                                                            icon={<Shapes className="size-3.5" aria-hidden="true" />}
                                                        >
                                                            {t((d) => d.pages.walletReports.colTop)}
                                                        </CellLabel>
                                                        {row.topCategory === null ? (
                                                            <span className="note">—</span>
                                                        ) : (
                                                            <Pill tone="accent">
                                                                <Shapes aria-hidden="true" />
                                                                {categoryLabel(row.topCategory)}
                                                            </Pill>
                                                        )}
                                                    </td>
                                                    <td className="col-hide">
                                                        <div className="bg-muted h-1.5 w-full overflow-hidden rounded-full">
                                                            <div
                                                                className="bg-destructive/60 h-full rounded-full"
                                                                style={{
                                                                    width: `calc(${row.outBar} * 100%)`,
                                                                }}
                                                            />
                                                        </div>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </DataTable>
                                )
                            ) : largest.length === 0 ? (
                                <EmptyState
                                    icon={<ChartNoAxesColumn className="size-5" />}
                                    title={t((d) => d.pages.walletReports.empty)}
                                />
                            ) : (
                                <DataTable
                                    stacked
                                    head={
                                        <>
                                            <th>{t((d) => d.pages.walletReports.date)}</th>
                                            <th>{t((d) => d.pages.walletReports.tabMerchant)}</th>
                                            <th className="col-figure">{t((d) => d.pages.walletReports.amount)}</th>
                                        </>
                                    }
                                >
                                    {largest.map((row) => (
                                        <tr key={row.id}>
                                            {/* The direction, said once more at the start of the
                                                row. The sign and the colour already carry it at the
                                                far end, and in a table mixing both ways the eye
                                                reaches the date first. */}
                                            <td className="whitespace-nowrap tabular-nums">
                                                <span className="flex items-center gap-2">
                                                    <span
                                                        className={`direction-mark ${
                                                            row.amountMinor < 0
                                                                ? 'bg-destructive/10 text-destructive'
                                                                : 'bg-success/10 text-success'
                                                        }`}
                                                    >
                                                        {row.amountMinor < 0 ? (
                                                            <ArrowUpRight className="size-3" aria-hidden="true" />
                                                        ) : (
                                                            <ArrowDownLeft className="size-3" aria-hidden="true" />
                                                        )}
                                                    </span>
                                                    {formatDate(row.bookedAt, locale)}
                                                </span>
                                            </td>
                                            <td className="col-primary">
                                                {row.counterparty ??
                                                    row.description ??
                                                    t((d) => d.pages.walletReports.noCounterparty)}
                                            </td>
                                            <td
                                                className={`col-figure font-semibold ${
                                                    row.amountMinor < 0 ? 'is-out' : 'is-in'
                                                }`}
                                            >
                                                <CellLabel icon={<Coins className="size-3.5" aria-hidden="true" />}>
                                                    {t((d) => d.pages.walletReports.amount)}
                                                </CellLabel>
                                                {figure(row.amountMinor, row.currencyCode)}
                                            </td>
                                        </tr>
                                    ))}
                                </DataTable>
                            )}
                        </Panel>

                        <Panel
                            title={t((d) => d.pages.walletReports.breakdown)}
                            description={t((d) => d.pages.walletReports.breakdownHint)}
                            icon={<ChartColumn className="size-4" aria-hidden="true" />}
                            aside={
                                <Tabs
                                    value={breakdownView}
                                    onChange={setBreakdownView}
                                    options={[
                                        {
                                            value: 'category',
                                            label: t((d) => d.pages.walletReports.tabCategory),
                                            icon: <Shapes className="size-3" aria-hidden="true" />,
                                        },
                                        {
                                            value: 'tag',
                                            label: t((d) => d.pages.walletReports.tabTag),
                                            icon: <TagIcon className="size-3" aria-hidden="true" />,
                                        },
                                        {
                                            value: 'merchant',
                                            label: t((d) => d.pages.walletReports.tabMerchant),
                                            icon: <Users className="size-3" aria-hidden="true" />,
                                        },
                                    ]}
                                />
                            }
                        >
                            {breakdown.length === 0 ? (
                                <EmptyState
                                    icon={<ChartNoAxesColumn className="size-5" />}
                                    title={t((d) => d.pages.walletReports.empty)}
                                />
                            ) : (
                                <div className="grid gap-4 lg:grid-cols-[.75fr_1.25fr]">
                                    <div className="flex items-center justify-center">
                                        <div className="chart-donut-lead">
                                            <Chart
                                                config={breakdownConfig}
                                                label={t((d) => d.pages.walletReports.breakdown)}
                                            />
                                            <div className="pointer-events-none absolute inset-0 grid place-items-center text-center">
                                                <div>
                                                    <p className="note">
                                                        {t((d) => d.pages.walletReports.totalExpenses)}
                                                    </p>
                                                    <p
                                                        className="mt-1 text-lg font-semibold tracking-tight"
                                                        title={money(breakdownTotal)}
                                                    >
                                                        {short(breakdownTotal)}
                                                    </p>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                    <ul className="divide-border divide-y">
                                        {breakdown.map((row) => (
                                            <li key={row.key} className="py-2.5 first:pt-0">
                                                <div className="flex items-baseline justify-between gap-3">
                                                    <span className="truncate text-xs font-semibold">{row.label}</span>
                                                    <span className="flex shrink-0 items-baseline gap-2">
                                                        <span className="note">
                                                            {breakdownTotal === 0
                                                                ? ''
                                                                : formatPercent(Number(row.share), locale, 0)}
                                                        </span>
                                                        <span
                                                            className="text-sm font-semibold tabular-nums"
                                                            title={money(row.totalMinor)}
                                                        >
                                                            {short(row.totalMinor)}
                                                        </span>
                                                    </span>
                                                </div>
                                                <div className="bg-muted mt-1.5 h-1.5 overflow-hidden rounded-full">
                                                    <div
                                                        className="bg-info/70 h-full rounded-full"
                                                        style={{
                                                            width: `calc(${row.bar} * 100%)`,
                                                        }}
                                                    />
                                                </div>
                                            </li>
                                        ))}
                                    </ul>
                                </div>
                            )}
                        </Panel>

                        <section className="report-split-wide grid gap-4">
                            <Panel
                                title={t((d) => d.pages.walletReports.movement)}
                                description={t((d) => d.pages.walletReports.movementHint)}
                                icon={<ArrowLeftRight className="size-4" aria-hidden="true" />}
                                flush
                                aside={
                                    <Tabs
                                        value={movementView}
                                        onChange={setMovementView}
                                        options={[
                                            {
                                                value: 'bank',
                                                label: t((d) => d.pages.walletReports.tabBank),
                                                icon: <Landmark className="size-3" aria-hidden="true" />,
                                            },
                                            {
                                                value: 'currency',
                                                label: t((d) => d.pages.walletReports.tabCurrency),
                                                icon: <Coins className="size-3" aria-hidden="true" />,
                                            },
                                            {
                                                value: 'account',
                                                label: t((d) => d.pages.walletReports.tabAccount),
                                                icon: <WalletCards className="size-3" aria-hidden="true" />,
                                            },
                                        ]}
                                    />
                                }
                            >
                                {movement.length === 0 ? (
                                    <EmptyState
                                        icon={<ChartNoAxesColumn className="size-5" />}
                                        title={t((d) => d.pages.walletReports.empty)}
                                    />
                                ) : (
                                    <>
                                        {/* The three figures the table below is a breakdown of, so the
                                            column totals never have to be added up by eye. */}
                                        <div className="divide-border border-border grid grid-cols-3 divide-x border-b">
                                            <div className="p-3 text-center">
                                                <p className="note">{t((d) => d.pages.walletReports.moneyIn)}</p>
                                                <p
                                                    className="text-success mt-1 text-sm font-semibold tabular-nums"
                                                    title={money(moneyIn)}
                                                >
                                                    {short(moneyIn)}
                                                </p>
                                            </div>
                                            <div className="p-3 text-center">
                                                <p className="note">{t((d) => d.pages.walletReports.moneyOut)}</p>
                                                <p
                                                    className="text-destructive mt-1 text-sm font-semibold tabular-nums"
                                                    title={money(-moneyOut)}
                                                >
                                                    {short(-moneyOut)}
                                                </p>
                                            </div>
                                            <div className="p-3 text-center">
                                                <p className="note">{t((d) => d.pages.walletReports.net)}</p>
                                                <p
                                                    className="mt-1 text-sm font-semibold tabular-nums"
                                                    title={money(moneyNet)}
                                                >
                                                    {short(moneyNet)}
                                                </p>
                                            </div>
                                        </div>
                                        <DataTable
                                            stacked
                                            head={
                                                <>
                                                    <th>{t((d) => d.pages.walletReports.source)}</th>
                                                    <th>{t((d) => d.pages.walletReports.currency)}</th>
                                                    <th className="col-figure">
                                                        {t((d) => d.pages.walletReports.moneyIn)}
                                                    </th>
                                                    <th className="col-figure">
                                                        {t((d) => d.pages.walletReports.moneyOut)}
                                                    </th>
                                                </>
                                            }
                                        >
                                            {movement.map((row) => (
                                                <tr key={row.key}>
                                                    <td className="col-primary font-semibold">{row.label}</td>
                                                    {/* The currency is a column on a wide screen and a
                                                        mark in the card's corner on a phone: it qualifies
                                                        the two figures under it, so it has to be read
                                                        before them rather than after. */}
                                                    <td className="col-end note">
                                                        <Pill>{row.currencyCode}</Pill>
                                                    </td>
                                                    <td className="col-figure is-in">
                                                        <CellLabel
                                                            icon={
                                                                <ArrowDownLeft
                                                                    className="size-3.5"
                                                                    aria-hidden="true"
                                                                />
                                                            }
                                                        >
                                                            {t((d) => d.pages.walletReports.moneyIn)}
                                                        </CellLabel>
                                                        {figure(row.inMinor, row.currencyCode)}
                                                    </td>
                                                    <td className="col-figure is-out">
                                                        <CellLabel
                                                            icon={
                                                                <ArrowUpRight className="size-3.5" aria-hidden="true" />
                                                            }
                                                        >
                                                            {t((d) => d.pages.walletReports.moneyOut)}
                                                        </CellLabel>
                                                        {figure(-row.outMinor, row.currencyCode)}
                                                    </td>
                                                </tr>
                                            ))}
                                        </DataTable>
                                    </>
                                )}
                            </Panel>

                            <Panel
                                title={t((d) => d.pages.walletReports.attention)}
                                description={t((d) => d.pages.walletReports.attentionHint)}
                                icon={<TriangleAlert className="size-4" aria-hidden="true" />}
                                flush
                            >
                                <div className="divide-border divide-y">
                                    {reports.attention.unclassifiedCount === 0 ? null : (
                                        <AttentionRow
                                            tone="warning"
                                            icon={<CircleHelp className="size-4" aria-hidden="true" />}
                                            title={t((d) => d.pages.walletReports.needsTreatment).replace(
                                                '{count}',
                                                String(reports.attention.unclassifiedCount),
                                            )}
                                            note={reports.attention.unclassifiedMinor
                                                .map((total) => short(total.totalMinor, total.currencyCode))
                                                .join(' · ')}
                                            onClick={() => {
                                                router.visit('/wallet/transactions');
                                            }}
                                        />
                                    )}
                                    {reports.attention.duplicateGroups === 0 ? null : (
                                        <AttentionRow
                                            tone="destructive"
                                            icon={<CopyCheck className="size-4" aria-hidden="true" />}
                                            title={t((d) => d.pages.walletReports.possibleDuplicates).replace(
                                                '{count}',
                                                String(reports.attention.duplicateGroups),
                                            )}
                                            note={t((d) => d.pages.walletReports.duplicatesNote)}
                                            onClick={() => {
                                                router.visit('/wallet/transactions');
                                            }}
                                        />
                                    )}
                                    {reports.attention.unclassifiedCount === 0 &&
                                    reports.attention.duplicateGroups === 0 ? (
                                        <p className="note p-4">{t((d) => d.pages.walletReports.allClear)}</p>
                                    ) : null}
                                </div>
                                <div className="border-border border-t p-4">
                                    <div className="mb-2 flex items-center justify-between">
                                        <span className="note font-semibold">
                                            {t((d) => d.pages.walletReports.completeness)}
                                        </span>
                                        <span className="text-xs font-semibold">{completeness}</span>
                                    </div>
                                    <div className="bg-muted h-1.5 overflow-hidden rounded-full">
                                        <div
                                            className="bg-info h-full rounded-full"
                                            style={{ width: `calc(${reports.attention.classifiedShare} * 100%)` }}
                                        />
                                    </div>
                                </div>
                            </Panel>
                        </section>
                    </>
                )}
            </Page>
        </>
    );
}

/**
 * How a figure moved against the period before it.
 *
 * The sign carries the colour, and `invert` flips which sign is the good one — spending more than
 * last year is a rise and bad news, income rising is the same rise and good news, and a tile that
 * coloured both green would be reporting the arithmetic rather than the meaning.
 */
/** How far a figure moved from the same length of time before, as the server measured it (a decimal). */
function Change(props: { change: string | null; note: string; invert?: boolean }): JSX.Element {
    const { locale } = useTranslation();

    if (props.change === null) {
        return <>{props.note}</>;
    }

    const rose = Number(props.change) > 0;
    const good = props.invert === true ? !rose : rose;

    return (
        <>
            <span className={good ? 'text-success font-semibold' : 'text-destructive font-semibold'}>
                {rose ? '+' : ''}
                {formatPercent(Number(props.change), locale, 1)}
            </span>{' '}
            {props.note}
        </>
    );
}

/** One thing to go and fix, as a row that goes there. */
function AttentionRow(props: {
    tone: 'warning' | 'destructive';
    icon: JSX.Element;
    title: string;
    note: string;
    onClick: () => void;
}): JSX.Element {
    return (
        <button
            type="button"
            className="hover:bg-secondary flex w-full items-center gap-3 px-4 py-3 text-left"
            onClick={props.onClick}
        >
            <span
                className={`grid size-8 shrink-0 place-items-center rounded-xl ${
                    props.tone === 'warning'
                        ? 'bg-amber-500/10 text-amber-700 dark:text-amber-400'
                        : 'bg-destructive/10 text-destructive'
                }`}
            >
                {props.icon}
            </span>
            <span className="min-w-0 flex-1">
                <span className="block text-xs font-semibold">{props.title}</span>
                <span className="note block">{props.note}</span>
            </span>
            <ChevronRight className="text-muted-foreground size-4 shrink-0" aria-hidden="true" />
        </button>
    );
}

/**
 * A ring with the figure it is a share of in the hole, and a label beside it.
 *
 * Local to this screen, which is its only reader. It was briefly shared on the assumption the taxes screen
 * wanted the same tile; that screen needed a ring with a legend of every slice instead, so sharing this one
 * left a component in the common set with a single consumer.
 */
function DonutTile(props: {
    config: ChartConfiguration;
    centre: string;
    centreNote: string;
    label: string;
    value: string;
    note: string;
}): JSX.Element {
    return (
        <div className="border-border flex items-center gap-4 rounded-xl border p-3">
            <div className="chart-donut">
                <Chart config={props.config} label={props.label} />
                <div className="pointer-events-none absolute inset-0 grid place-items-center text-center">
                    <div>
                        <p className="text-base font-semibold">{props.centre}</p>
                        <p className="note donut-note">{props.centreNote}</p>
                    </div>
                </div>
            </div>
            <div className="min-w-0">
                <p className="metric-label">{props.label}</p>
                <p className="mt-1 truncate text-sm font-semibold">{props.value}</p>
                <p className="note mt-1">{props.note}</p>
            </div>
        </div>
    );
}

/** A ring, not a pie: the hole carries the whole, which the slices are shares of. */
function doughnutConfig(values: number[], colors: string[]): ChartConfiguration<'doughnut'> {
    return {
        type: 'doughnut',
        data: { labels: [], datasets: [{ data: values, backgroundColor: colors, borderWidth: 0 }] },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            cutout: '72%',
            plugins: { legend: { display: false }, tooltip: { enabled: false } },
        },
    };
}

/**
 * One month read whole, in the year report's own vocabulary.
 *
 * It asks a narrower question than the year — where did this month's money come from, and where did
 * it go — so it leads with the four headline figures, then breaks spending down exactly as the year's
 * breakdown panel does (by category, tag or party), sets income beside it, draws the month day by day,
 * and lists every counterparty in a table that pages in the database. Every component here is one the
 * year report already uses; nothing is a second way of drawing something this screen already has.
 */
function MonthView(props: {
    subjectId: string;
    month: string;
    report: MonthReport | null;
    failed: boolean;
    onBack: () => void;
}): JSX.Element {
    const { t, locale } = useTranslation();
    /** The currency the figures speak in, when the month holds more than one. */
    const [selected, setSelected] = useState('');
    const [breakdownView, setBreakdownView] = useState<'category' | 'tag' | 'merchant'>('merchant');
    const [wentAll, setWentAll] = useState(false);
    const [incomeAll, setIncomeAll] = useState(false);
    const [direction, setDirection] = useState<'out' | 'in'>('out');
    const [payPage, setPayPage] = useState(0);
    /** The payees page, tagged with the request it answers so a stale page never shows against a new one. */
    const [payees, setPayees] = useState<{ sig: string; subjectId: string; data: MonthPayees } | null>(null);
    const [payeesFailed, setPayeesFailed] = useState('');

    const report = props.report;
    const currencies = useMemo(() => [...new Set((report?.summary ?? []).map((row) => row.currencyCode))], [report]);
    const currency = currencies.includes(selected) ? selected : (currencies[0] ?? '');

    const monthName = new Date(`${props.month}-01T00:00:00Z`).toLocaleDateString(locale, {
        month: 'long',
        year: 'numeric',
        timeZone: 'UTC',
    });
    const year = props.month.slice(0, 4);

    const money = (minor: number): string => formatMinor(minor, currency, locale);
    const short = (minor: number): string => `${formatCompact(minor / 100, locale)} ${currency}`;
    const figure = (minor: number): JSX.Element => <span title={money(minor)}>{short(minor)}</span>;
    const dayName = (day: string): string =>
        new Date(`${day}T00:00:00Z`).toLocaleDateString(locale, { day: 'numeric', month: 'short', timeZone: 'UTC' });

    const summary = report?.summary.find((row) => row.currencyCode === currency) ?? null;
    const pace = report?.pace.find((row) => row.currencyCode === currency) ?? null;
    const days = useMemo(
        () => report?.daily.find((row) => row.currencyCode === currency)?.days ?? [],
        [report, currency],
    );

    // The payees table pages from its own endpoint, so the month view never holds every party at once.
    // Keyed by the request it answers rather than cleared up front, to avoid a synchronous reset here.
    useEffect(() => {
        if (props.subjectId === '' || currency === '') {
            return;
        }

        let active = true;
        const sig = `${props.month}|${currency}|${direction}|${String(payPage)}`;
        const query = new URLSearchParams({
            month: props.month,
            currency,
            direction,
            page: String(payPage),
        }).toString();

        apiRequest(`/v1/subjects/${encodeURIComponent(props.subjectId)}/wallet/reports/month/payees?${query}`).then(
            (text: string) => {
                if (active) {
                    setPayees({ sig, subjectId: props.subjectId, data: parseMonthPayees(JSON.parse(text)) });
                    setPayeesFailed('');
                }
            },
            () => {
                if (active) {
                    setPayeesFailed(sig);
                }
            },
        );

        return () => {
            active = false;
        };
    }, [props.subjectId, props.month, currency, direction, payPage]);

    // Every chart config below is memoized, because the `Chart` component rebuilds its canvas whenever
    // the `config` prop changes by reference. Left as plain per-render values, each config was a new
    // object on every state change — a payees fetch resolving, a tab in another panel — so all three
    // charts tore down and re-animated at once. Memoized, a chart redraws only when its own data moves.
    const breakdownSet = useMemo(
        () => report?.breakdowns.find((row) => row.currencyCode === currency)?.[breakdownView] ?? null,
        [report, currency, breakdownView],
    );
    const wentRows = useMemo(
        () =>
            (breakdownSet?.rows ?? []).map((row) => ({
                key: row.key,
                label:
                    breakdownView === 'category'
                        ? t((d) => d.pages.walletTransactions.categories[row.key] ?? row.key)
                        : breakdownView === 'tag'
                          ? row.name === null || row.name === ''
                              ? t((d) => d.pages.walletReports.untagged)
                              : row.name
                          : (row.name ?? t((d) => d.pages.walletReports.noCounterparty)),
                totalMinor: row.totalMinor,
                share: row.share,
                bar: row.bar,
            })),
        [breakdownSet, breakdownView, t],
    );
    const wentTotal = breakdownSet?.totalMinor ?? 0;
    const wentShown = useMemo(() => (wentAll ? wentRows : wentRows.slice(0, 5)), [wentRows, wentAll]);

    const incomeSet = useMemo(
        () => report?.income.find((row) => row.currencyCode === currency) ?? null,
        [report, currency],
    );
    const incomeRows = useMemo(
        () =>
            (incomeSet?.rows ?? []).map((row) => ({
                key: row.key,
                label: row.name ?? t((d) => d.pages.walletReports.noCounterparty),
                totalMinor: row.totalMinor,
                share: row.share,
                bar: row.bar,
            })),
        [incomeSet, t],
    );
    const incomeTotal = incomeSet?.totalMinor ?? 0;
    const incomeShown = useMemo(() => (incomeAll ? incomeRows : incomeRows.slice(0, 5)), [incomeRows, incomeAll]);

    const wentDonut = useMemo<ChartConfiguration>(
        () =>
            doughnutConfig(
                wentShown.slice(0, 6).map((row) => Number(row.share)),
                [
                    themeColor('--info', 0.9),
                    themeColor('--info', 0.7),
                    themeColor('--info', 0.5),
                    themeColor('--info', 0.35),
                    themeColor('--info', 0.22),
                    themeColor('--muted-foreground', 0.25),
                ],
            ),
        [wentShown],
    );
    const incomeDonut = useMemo<ChartConfiguration>(
        () =>
            doughnutConfig(
                incomeShown.slice(0, 6).map((row) => Number(row.share)),
                [
                    themeColor('--success', 0.85),
                    themeColor('--success', 0.6),
                    themeColor('--success', 0.4),
                    themeColor('--success', 0.28),
                    themeColor('--success', 0.18),
                    themeColor('--muted-foreground', 0.25),
                ],
            ),
        [incomeShown],
    );

    // In and out on the same days, side by side — the question "which days did money move, and which
    // way" is answered by one chart, not a toggle between two. Received is the income green, spent the
    // same blue as the "where it went" donut, so the colours mean the same thing up and down the page.
    const dailyConfig = useMemo<ChartConfiguration>(() => {
        const ink = themeColor('--muted-foreground');
        const grid = themeColor('--border');
        const label = (day: string): string =>
            new Date(`${day}T00:00:00Z`).toLocaleDateString(locale, {
                day: 'numeric',
                month: 'short',
                timeZone: 'UTC',
            });

        return {
            type: 'bar',
            data: {
                labels: days.map((day) => label(day.day)),
                datasets: [
                    {
                        label: t((d) => d.pages.walletReports.moneyOut),
                        data: days.map((day) => day.outMinor / 100),
                        backgroundColor: themeColor('--info', 0.85),
                        borderRadius: 3,
                        maxBarThickness: 14,
                    },
                    {
                        label: t((d) => d.pages.walletReports.moneyIn),
                        data: days.map((day) => day.inMinor / 100),
                        backgroundColor: themeColor('--success', 0.85),
                        borderRadius: 3,
                        maxBarThickness: 14,
                    },
                ],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                interaction: { mode: 'index', intersect: false },
                plugins: {
                    legend: {
                        display: true,
                        position: 'top',
                        align: 'end',
                        labels: { color: ink, boxWidth: 10, boxHeight: 10, usePointStyle: true, font: { size: 11 } },
                    },
                    tooltip: {
                        callbacks: {
                            label: (item) =>
                                `${item.dataset.label ?? ''}: ${formatMinor(Math.round((item.parsed.y ?? 0) * 100), currency, locale)}`,
                        },
                    },
                },
                scales: {
                    x: {
                        grid: { display: false },
                        ticks: { color: ink, font: { size: 10 }, maxRotation: 0, autoSkip: true, maxTicksLimit: 9 },
                    },
                    y: {
                        beginAtZero: true,
                        border: { display: false },
                        grid: { color: grid },
                        ticks: {
                            color: ink,
                            font: { size: 10 },
                            callback: (tick) => formatCompact(typeof tick === 'number' ? tick : Number(tick), locale),
                        },
                    },
                },
            },
        };
    }, [days, currency, locale, t]);

    const paySig = `${props.month}|${currency}|${direction}|${String(payPage)}`;
    // The last page loaded, shown dimmed while the one asked for is on its way — see `DataTable`'s
    // `busy`. Only this taxpayer's: another's payees are never shown in their place.
    const pageData = payees !== null && payees.subjectId === props.subjectId ? payees.data : null;
    const payeesBusy = pageData !== null && payees?.sig !== paySig;

    // Two letters for the table's avatar — first of the first word, first of the next. A party with no
    // decrypted name (a blind-index-only group) falls back to a neutral mark rather than an empty disc.
    const initials = (name: string | null): string => {
        if (name === null || name.trim() === '') {
            return '?';
        }

        const parts = name.trim().split(/\s+/);
        const mark = `${parts[0]?.[0] ?? ''}${parts[1]?.[0] ?? ''}`.toUpperCase();

        return mark === '' ? '?' : mark;
    };

    const rankedList = (
        rows: Array<{ key: string; label: string; totalMinor: number; share: string; bar: string }>,
        total: number,
    ): JSX.Element => (
        <ul className="divide-border divide-y">
            {rows.map((row) => (
                <li key={row.key} className="py-2.5 first:pt-0">
                    <div className="flex items-baseline justify-between gap-3">
                        <span className="truncate text-xs font-semibold">{row.label}</span>
                        <span className="flex shrink-0 items-baseline gap-2">
                            <span className="note">
                                {total === 0 ? '' : formatPercent(Number(row.share), locale, 0)}
                            </span>
                            <span className="text-sm font-semibold tabular-nums" title={money(row.totalMinor)}>
                                {short(row.totalMinor)}
                            </span>
                        </span>
                    </div>
                    <div className="bg-muted mt-1.5 h-1.5 overflow-hidden rounded-full">
                        <div className="bg-info/70 h-full rounded-full" style={{ width: `calc(${row.bar} * 100%)` }} />
                    </div>
                </li>
            ))}
        </ul>
    );

    const showMore = (shown: number, all: number, expanded: boolean, toggle: () => void): JSX.Element | null => {
        if (all <= shown && !expanded) {
            return null;
        }

        return (
            <button type="button" className="text-info hover:text-info/80 mt-3 text-xs font-semibold" onClick={toggle}>
                {expanded
                    ? t((d) => d.pages.walletReports.showLess)
                    : t((d) => d.pages.walletReports.showMore).replace('{count}', String(all - shown))}
            </button>
        );
    };

    return (
        <>
            <Head title={monthName} />
            <Page title={monthName} lede={t((d) => d.pages.walletReports.monthGlance)}>
                <div className="flex flex-wrap items-center gap-2">
                    <PanelButton inline onClick={props.onBack}>
                        <ChevronLeft className="size-3.5" aria-hidden="true" />
                        {t((d) => d.pages.walletReports.backToYear).replace('{year}', year)}
                    </PanelButton>
                    {currencies.length < 2 ? null : (
                        <Tabs
                            value={currency}
                            onChange={setSelected}
                            options={currencies.map((code) => ({ value: code, label: code }))}
                        />
                    )}
                    {report?.inProgress === true ? (
                        <Pill>
                            {t((d) => d.pages.walletReports.dayProgress)
                                .replace('{elapsed}', String(report.daysElapsed))
                                .replace('{total}', String(report.daysInMonth))}
                        </Pill>
                    ) : null}
                </div>

                {props.failed ? <p className="note">{t((d) => d.pages.walletReports.loadFailed)}</p> : null}

                {report === null && !props.failed ? (
                    <div className="space-y-4">
                        <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                            {[0, 1, 2, 3].map((index) => (
                                <Skeleton key={index} className="tile h-20 w-full" />
                            ))}
                        </div>
                        <Skeleton className="tile h-72 w-full" />
                    </div>
                ) : null}

                {report === null ? null : (
                    <>
                        <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                            <MonthKpi
                                tone="in"
                                icon={<ArrowDownLeft className="size-4" aria-hidden="true" />}
                                label={t((d) => d.pages.walletReports.moneyIn)}
                                value={figure(summary?.inMinor ?? 0)}
                                sub={
                                    <Change
                                        change={summary?.inChange ?? null}
                                        note={t((d) => d.pages.walletReports.vsLastMonth)}
                                    />
                                }
                            />
                            <MonthKpi
                                tone="out"
                                icon={<ArrowUpRight className="size-4" aria-hidden="true" />}
                                label={t((d) => d.pages.walletReports.moneyOut)}
                                value={figure(summary?.outMinor ?? 0)}
                                sub={
                                    <Change
                                        change={summary?.outChange ?? null}
                                        note={t((d) => d.pages.walletReports.vsLastMonth)}
                                        invert
                                    />
                                }
                            />
                            <MonthKpi
                                tone="net"
                                icon={<ArrowLeftRight className="size-4" aria-hidden="true" />}
                                label={t((d) => d.pages.walletReports.net)}
                                value={figure(summary?.netMinor ?? 0)}
                            />
                            {report.inProgress ? (
                                <MonthKpi
                                    tone="plain"
                                    icon={<TrendingUp className="size-4" aria-hidden="true" />}
                                    label={t((d) => d.pages.walletReports.projected)}
                                    value={figure(pace?.projectedOutMinor ?? 0)}
                                    sub={
                                        <span className="note">{`${short(pace?.avgOutMinor ?? 0)} / ${t((d) => d.pages.walletReports.perDay).toLowerCase()}`}</span>
                                    }
                                />
                            ) : (
                                <MonthKpi
                                    tone="plain"
                                    icon={<Trophy className="size-4" aria-hidden="true" />}
                                    label={t((d) => d.pages.walletReports.biggestDay)}
                                    value={figure(pace?.biggestOutMinor ?? 0)}
                                    sub={
                                        pace?.biggestDay == null ? null : (
                                            <span className="note">{dayName(pace.biggestDay)}</span>
                                        )
                                    }
                                />
                            )}
                        </div>

                        <section className="grid gap-4 lg:grid-cols-2">
                            <Panel
                                title={t((d) => d.pages.walletReports.wentTo)}
                                description={t((d) => d.pages.walletReports.wentToHint)}
                                icon={<ArrowUpRight className="size-4" aria-hidden="true" />}
                                aside={
                                    <Tabs
                                        value={breakdownView}
                                        onChange={setBreakdownView}
                                        options={[
                                            {
                                                value: 'category',
                                                label: t((d) => d.pages.walletReports.tabCategory),
                                                icon: <Shapes className="size-3" aria-hidden="true" />,
                                            },
                                            {
                                                value: 'tag',
                                                label: t((d) => d.pages.walletReports.tabTag),
                                                icon: <TagIcon className="size-3" aria-hidden="true" />,
                                            },
                                            {
                                                value: 'merchant',
                                                label: t((d) => d.pages.walletReports.tabMerchant),
                                                icon: <Users className="size-3" aria-hidden="true" />,
                                            },
                                        ]}
                                    />
                                }
                            >
                                {wentRows.length === 0 ? (
                                    <EmptyState
                                        icon={<ChartNoAxesColumn className="size-5" />}
                                        title={t((d) => d.pages.walletReports.empty)}
                                    />
                                ) : (
                                    <div className="grid gap-4 lg:grid-cols-[.7fr_1.3fr]">
                                        <div className="flex items-center justify-center">
                                            <div className="chart-donut-lead">
                                                <Chart
                                                    config={wentDonut}
                                                    label={t((d) => d.pages.walletReports.wentTo)}
                                                />
                                                <div className="pointer-events-none absolute inset-0 grid place-items-center text-center">
                                                    <div>
                                                        <p className="note">
                                                            {t((d) => d.pages.walletReports.moneyOut)}
                                                        </p>
                                                        <p
                                                            className="mt-1 text-lg font-semibold tracking-tight"
                                                            title={money(wentTotal)}
                                                        >
                                                            {short(wentTotal)}
                                                        </p>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        <div>
                                            {rankedList(wentShown, wentTotal)}
                                            {showMore(5, wentRows.length, wentAll, () => {
                                                setWentAll((value) => !value);
                                            })}
                                        </div>
                                    </div>
                                )}
                            </Panel>

                            <Panel
                                title={t((d) => d.pages.walletReports.cameFrom)}
                                description={t((d) => d.pages.walletReports.cameFromHint)}
                                icon={<ArrowDownLeft className="size-4" aria-hidden="true" />}
                            >
                                {incomeRows.length === 0 ? (
                                    <EmptyState
                                        icon={<ArrowDownLeft className="size-5" />}
                                        title={t((d) => d.pages.walletReports.empty)}
                                    />
                                ) : (
                                    <div className="grid gap-4 sm:grid-cols-[.7fr_1.3fr]">
                                        <div className="flex items-center justify-center">
                                            <div className="chart-donut-lead">
                                                <Chart
                                                    config={incomeDonut}
                                                    label={t((d) => d.pages.walletReports.cameFrom)}
                                                />
                                                <div className="pointer-events-none absolute inset-0 grid place-items-center text-center">
                                                    <div>
                                                        <p className="note">
                                                            {t((d) => d.pages.walletReports.moneyIn)}
                                                        </p>
                                                        <p
                                                            className="mt-1 text-lg font-semibold tracking-tight"
                                                            title={money(incomeTotal)}
                                                        >
                                                            {short(incomeTotal)}
                                                        </p>
                                                    </div>
                                                </div>
                                            </div>
                                        </div>
                                        <div>
                                            {rankedList(incomeShown, incomeTotal)}
                                            {showMore(5, incomeRows.length, incomeAll, () => {
                                                setIncomeAll((value) => !value);
                                            })}
                                        </div>
                                    </div>
                                )}
                            </Panel>
                        </section>

                        <Panel
                            title={t((d) => d.pages.walletReports.dailySpend)}
                            description={t((d) => d.pages.walletReports.dailySpendHint)}
                            icon={<ChartColumn className="size-4" aria-hidden="true" />}
                        >
                            {days.length === 0 ? (
                                <EmptyState
                                    icon={<ChartColumn className="size-5" />}
                                    title={t((d) => d.pages.walletReports.empty)}
                                />
                            ) : (
                                <div className="-mx-1 overflow-x-auto px-1">
                                    <div
                                        className="chart-tall"
                                        style={{ minWidth: `${String(Math.max(360, days.length * 22))}px` }}
                                    >
                                        <Chart
                                            config={dailyConfig}
                                            label={t((d) => d.pages.walletReports.dailySpend)}
                                        />
                                    </div>
                                </div>
                            )}
                        </Panel>

                        <Panel
                            title={t((d) => d.pages.walletReports.payees)}
                            description={t((d) => d.pages.walletReports.payeesHint)}
                            icon={<Users className="size-4" aria-hidden="true" />}
                            flush
                            aside={
                                <Tabs
                                    value={direction}
                                    onChange={(value) => {
                                        setDirection(value);
                                        setPayPage(0);
                                    }}
                                    options={[
                                        {
                                            value: 'out',
                                            label: t((d) => d.pages.walletReports.paidTo),
                                            icon: <ArrowUpRight className="size-3" aria-hidden="true" />,
                                        },
                                        {
                                            value: 'in',
                                            label: t((d) => d.pages.walletReports.receivedFrom),
                                            icon: <ArrowDownLeft className="size-3" aria-hidden="true" />,
                                        },
                                    ]}
                                />
                            }
                        >
                            {payeesFailed === paySig ? (
                                <p className="note p-4">{t((d) => d.pages.walletReports.loadFailed)}</p>
                            ) : pageData === null || (payeesBusy && pageData.rows.length === 0) ? (
                                <Skeleton className="m-4 h-64" />
                            ) : pageData.rows.length === 0 ? (
                                <EmptyState
                                    icon={<Users className="size-5" />}
                                    title={t((d) => d.pages.walletReports.empty)}
                                />
                            ) : (
                                <>
                                    <DataTable
                                        stacked
                                        busy={payeesBusy}
                                        head={
                                            <>
                                                <th>{t((d) => d.pages.walletReports.colPayee)}</th>
                                                <th>{t((d) => d.pages.walletReports.colTags)}</th>
                                                <th className="col-figure">{t((d) => d.pages.walletReports.amount)}</th>
                                                <th className="col-figure">{t((d) => d.pages.walletReports.colTxs)}</th>
                                                <th>{t((d) => d.pages.walletReports.colShare)}</th>
                                            </>
                                        }
                                    >
                                        {pageData.rows.map((row) => {
                                            const category = row.category;

                                            return (
                                                <tr key={row.key}>
                                                    <td className="col-primary">
                                                        <span className="flex items-center gap-2.5">
                                                            <Avatar initials={initials(row.name)} />
                                                            <span className="min-w-0">
                                                                <span className="block truncate font-semibold">
                                                                    {row.name ??
                                                                        t((d) => d.pages.walletReports.noCounterparty)}
                                                                </span>
                                                                {category !== null ? (
                                                                    <span className="note block truncate">
                                                                        {t(
                                                                            (d) =>
                                                                                d.pages.walletTransactions.categories[
                                                                                    category
                                                                                ] ?? category,
                                                                        )}
                                                                    </span>
                                                                ) : null}
                                                            </span>
                                                        </span>
                                                    </td>
                                                    <td>
                                                        {row.tags.length === 0 ? (
                                                            <span className="note">—</span>
                                                        ) : (
                                                            <span className="flex flex-wrap gap-1">
                                                                {row.tags.map((tag) => (
                                                                    <Pill key={tag} tone="accent">
                                                                        {tag}
                                                                    </Pill>
                                                                ))}
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td className="col-figure">
                                                        <CellLabel
                                                            icon={<Coins className="size-3.5" aria-hidden="true" />}
                                                        >
                                                            {t((d) => d.pages.walletReports.amount)}
                                                        </CellLabel>
                                                        {figure(row.totalMinor)}
                                                    </td>
                                                    <td className="col-figure">
                                                        <CellLabel
                                                            icon={<Hash className="size-3.5" aria-hidden="true" />}
                                                        >
                                                            {t((d) => d.pages.walletReports.colTxs)}
                                                        </CellLabel>
                                                        {/* A party with no name has nothing the list could
                                                            search for, so its count stays a number. */}
                                                        {row.name === null ? (
                                                            <span className="tabular-nums">{row.count}</span>
                                                        ) : (
                                                            <TransactionsCount
                                                                count={row.count}
                                                                link={{
                                                                    ...monthDates(props.month),
                                                                    currency,
                                                                    direction: direction === 'out' ? 'OUT' : 'IN',
                                                                    counterparty: row.name,
                                                                }}
                                                            />
                                                        )}
                                                    </td>
                                                    <td>
                                                        <CellLabel
                                                            icon={
                                                                <ChartColumn className="size-3.5" aria-hidden="true" />
                                                            }
                                                        >
                                                            {t((d) => d.pages.walletReports.colShare)}
                                                        </CellLabel>
                                                        <span className="flex items-center gap-2">
                                                            <span className="bg-muted h-1.5 w-full max-w-28 overflow-hidden rounded-full">
                                                                <span
                                                                    className="bg-info/70 block h-full rounded-full"
                                                                    style={{ width: `calc(${row.bar} * 100%)` }}
                                                                />
                                                            </span>
                                                            <span className="note tabular-nums">
                                                                {formatPercent(Number(row.share), locale, 1)}
                                                            </span>
                                                        </span>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </DataTable>
                                    <div className="px-4 py-3">
                                        <Pagination
                                            page={payPage + 1}
                                            pageSize={pageData.perPage}
                                            total={pageData.total}
                                            unit={t((d) => d.pages.walletReports.payeesUnit)}
                                            onPageChange={(page) => {
                                                setPayPage(page - 1);
                                            }}
                                            onPageSizeChange={null}
                                        />
                                    </div>
                                </>
                            )}
                        </Panel>
                    </>
                )}
            </Page>
        </>
    );
}

/**
 * One headline figure as a compact card: an icon tile that colours by what the figure is, the label,
 * the number, and a small qualifier beside it.
 *
 * Lower than the year report's {@link Stat} and led by the tile rather than the number, because this
 * row is a glance — four figures read at once — not four panels each making a case. The tile's colour
 * is the whole cue: green took in, red paid out, blue the balance between them.
 */
function MonthKpi(props: {
    tone: 'in' | 'out' | 'net' | 'plain';
    icon: JSX.Element;
    label: string;
    value: JSX.Element;
    sub?: JSX.Element | null;
}): JSX.Element {
    const tile =
        props.tone === 'in'
            ? 'bg-success/10 text-success'
            : props.tone === 'out'
              ? 'bg-destructive/10 text-destructive'
              : props.tone === 'net'
                ? 'bg-info/10 text-info'
                : 'bg-muted text-muted-foreground';

    return (
        <div className="border-border bg-card flex items-center gap-3 rounded-xl border p-3">
            <span className={`grid size-10 shrink-0 place-items-center rounded-lg ${tile}`}>{props.icon}</span>
            <div className="min-w-0">
                <div className="text-muted-foreground text-xs font-semibold">{props.label}</div>
                <div className="mt-0.5 flex items-baseline gap-2">
                    <span className="text-lg font-semibold tracking-tight tabular-nums">{props.value}</span>
                    {props.sub === undefined || props.sub === null ? null : (
                        <span className="min-w-0 truncate">{props.sub}</span>
                    )}
                </div>
            </div>
        </div>
    );
}

/**
 * A count of transactions that opens the list narrowed to exactly those — the month, the currency,
 * the payee, whichever the figure was counted over.
 */
function TransactionsCount(props: { count: number; link: TransactionLink }): JSX.Element {
    const { t } = useTranslation();

    return (
        <Link
            href={transactionsHref(props.link)}
            className="hover:text-info tabular-nums underline decoration-dotted underline-offset-4"
            title={t((d) => d.pages.walletReports.showTransactions)}
        >
            {props.count}
        </Link>
    );
}
