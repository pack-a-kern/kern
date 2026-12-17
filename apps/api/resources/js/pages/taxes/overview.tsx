import { useEffect, useState, type JSX } from 'react';
import {
    Calculator,
    ChevronDown,
    ChevronRight,
    CalendarDays,
    Download,
    EllipsisVertical,
    FileText,
    HeartPulse,
    Info,
    Landmark,
    Layers,
    Loader2,
    Lock,
    LockOpen,
    PiggyBank,
    Receipt,
    Tags,
    TriangleAlert,
    Wallet,
} from 'lucide-react';

import { IncomeSources } from '../../components/taxes/IncomeSources';
import { PaymentDue } from '../../components/taxes/PaymentDue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '../../components/ui/dropdown-menu';
import { Tooltip, TooltipContent, TooltipTrigger } from '../../components/ui/tooltip';
import { IconBadge, Kpi, Page, Panel, PanelButton, PanelSelect, Pill, Status } from '../../components/panel';
import { TaxMascotEmpty } from '../../components/TaxMascot';
import { useRememberedState } from '../../hooks/useRememberedState';
import { useTranslation } from '../../i18n';
import { reportApiFailure } from '../../lib/apiErrors';
import { formatAmount, formatCompact, formatDateTime, formatPercent } from '../../lib/format';
import { apiRequest, apiRequestBinary } from '../../lib/http';
import { useActiveSubjectId } from '../../hooks/useActiveSubjectId';
import { splitByCounting, taxesInOrder } from '../../lib/taxLines';
import { themeColor } from '../../lib/themeColor';
import { obj, str } from '../../lib/json';

/**
 * One line of a draft assessment: a figure and the reasoning behind it.
 *
 * `trace` is carried but not rendered here. It names the rule version, every step, and the source sections the
 * rule was built from — which is `/taxes/explain`'s subject, and showing a wall of it beside each figure would
 * bury the number somebody pressed a button for.
 */
interface Line {
    taxCode: string;
    categoryCode: string;
    taxableBaseMinor: number;
    rateDecimal: string | null;
    taxMinor: number;
    explanationKey: string;
    /**
     * What the rule summed before anything else — the income this figure came from, shown beside the base so a
     * contribution on a threshold still says what was earned. Minor units, formatted here like every other
     * amount.
     */
    incomeMinor: number | null;
    /** How the rule got from that income to the base, as the step recorded it. */
    baseReached: Record<string, string> | null;
}

interface Assessment {
    /** A new one for every calculation: the old draft is replaced, not changed. */
    id: string;
    fiscalYear: number;
    status: string;
    /** When it was computed. A draft read back a week later is only worth reading with its date on it. */
    computedAt: string | null;
    lines: Line[];
    /**
     * What each tax comes to, as the assessment recorded it.
     *
     * Read rather than added up here. A screen that sums money is a second place money is decided, and the two
     * drift; these are the figures `tax_assessments.totals_json` holds, which is what the assessment itself says
     * is owed.
     */
    totals: Record<string, number>;
    /** What the year comes to across every tax, added by the server from those totals. */
    totalOwedMinor: number;
    /** What the bill is made of: each tax owed, largest first, with its share of the bill as a decimal. */
    composition: { taxCode: string; minor: number; share: string }[];
    /** The year's income, from the facts — where each income exists exactly once. */
    incomeAssessedMinor: number;
}

function int(row: Record<string, unknown>, key: string): number {
    return typeof row[key] === 'number' ? row[key] : 0;
}

function parse(payload: unknown): Assessment {
    const body = obj(payload);

    const totals: Record<string, number> = {};

    for (const [taxCode, total] of Object.entries(obj(body.totals))) {
        const minor = obj(total).minor_units;

        if (typeof minor === 'number') {
            totals[taxCode] = minor;
        }
    }

    return {
        id: str(body, 'id'),
        fiscalYear: int(body, 'fiscal_year'),
        status: str(body, 'status'),
        computedAt: typeof body.computed_at === 'string' ? body.computed_at : null,
        totals,
        totalOwedMinor: int(body, 'total_owed_minor'),
        composition: (Array.isArray(body.composition) ? body.composition : []).map((entry) => {
            const row = obj(entry);

            return { taxCode: str(row, 'tax_code'), minor: int(row, 'minor_units'), share: str(row, 'share') };
        }),
        incomeAssessedMinor: int(body, 'income_assessed_minor'),
        lines: (Array.isArray(body.lines) ? body.lines : []).map((entry): Line => {
            const row = obj(entry);

            return {
                taxCode: str(row, 'tax_code'),
                categoryCode: str(row, 'category_code'),
                taxableBaseMinor: int(row, 'taxable_base_minor'),
                rateDecimal: typeof row.rate_decimal === 'string' ? row.rate_decimal : null,
                taxMinor: int(row, 'tax_minor'),
                explanationKey: str(row, 'explanation_key'),
                incomeMinor: typeof row.income_minor === 'number' ? row.income_minor : null,
                baseReached:
                    typeof row.base_reached === 'object' && row.base_reached !== null
                        ? (row.base_reached as Record<string, string>)
                        : null,
            };
        }),
    };
}

/**
 * A mark for each tax, so the three are told apart before the words are read.
 *
 * A tax this screen has not been taught about gets the generic one rather than none: an unmarked group beside
 * three marked ones reads as broken, where a neutral mark reads as "new".
 */
function taxIcon(taxCode: string): JSX.Element {
    switch (taxCode) {
        case 'CAS':
            return <PiggyBank className="size-4" aria-hidden="true" />;
        case 'CASS':
            return <HeartPulse className="size-4" aria-hidden="true" />;
        default:
            return <Landmark className="size-4" aria-hidden="true" />;
    }
}

/**
 * A line's name under its tax: the category's own, except the health contribution's on other income,
 * which is not one category but rent, dividends, interest and investments counted together.
 */
function componentName(taxCode: string, categoryCode: string, t: ReturnType<typeof useTranslation>['t']): string {
    if (taxCode === 'CASS' && categoryCode === 'OTHER_INCOME') {
        return t((d) => d.pages.taxes.componentCassOtherIncome);
    }

    return t((d) => d.pages.walletTransactions.categories[categoryCode] ?? categoryCode);
}

/**
 * One line that counted something, as a small card: which tax and which income, what the rule concluded as
 * badges, then three figures — the income, the part taxed at its rate, what is due — and the rule's own words.
 *
 * Only lines with income or a figure owed come here; the rest fold under "other rules checked", because a
 * column of zeros was most of what this card used to say.
 */
function TaxLineCard({ line }: { line: Line }): JSX.Element {
    const { t, locale } = useTranslation();
    const ron = (minor: number): string => formatAmount(minor / 100, 'RON', locale);
    const wages = line.baseReached?.threshold_in_wages;
    const quota = line.baseReached?.quota === undefined ? null : line.baseReached;
    const badge = taxBadgeStyle(line.taxCode);

    return (
        <article className="tax-line">
            <div className="flex flex-wrap items-start gap-x-3 gap-y-2">
                {/* The card's own tax, in its colour on its ground: the summary's mark, made the card's. */}
                <span className="tax-group-mark" style={badge} aria-hidden="true">
                    {taxIcon(line.taxCode)}
                </span>
                <div className="min-w-0 flex-1">
                    <p className="eyebrow" style={{ color: taxWash(line.taxCode, 1) }}>
                        {taxName(line.taxCode, t)}
                    </p>
                    <h4 className="mt-0.5 text-sm font-semibold">
                        {componentName(line.taxCode, line.categoryCode, t)}
                    </h4>
                </div>
                {/* Why the base is not the income — the step people most want to see, and the reason two
                    different incomes can owe the same. Beside the name while there is room; on a phone under it,
                    indented to the name, so a long name is not squeezed into a column beside the badge. */}
                <div className="flex flex-wrap justify-end gap-1.5 max-sm:basis-full max-sm:justify-start max-sm:pl-11">
                    {wages === undefined ? null : wages === 'none' ? (
                        <Pill>{t((d) => d.pages.taxes.belowThreshold)}</Pill>
                    ) : (
                        <Pill tone="accent">{t((d) => d.pages.taxes.thresholdReached).replace('{wages}', wages)}</Pill>
                    )}
                    {quota === null ? null : (
                        <Pill>
                            {t((d) => d.pages.taxes.quotaDeducted).replace(
                                '{deducted}',
                                quota.deducted_minor === undefined
                                    ? (quota.deducted ?? '')
                                    : ron(Number(quota.deducted_minor)),
                            )}
                        </Pill>
                    )}
                </div>
            </div>

            {/* The sum as it was worked, left to right: what came in, the part the law taxes, what that comes
                to. One strip with steps between rather than three loose figures, and the last in the tax's own
                colour — it is the one the card is about. */}
            <dl className="tax-line-figures">
                <div>
                    <dt>{t((d) => d.pages.taxes.componentIncome)}</dt>
                    <dd>{line.incomeMinor === null ? '—' : ron(line.incomeMinor)}</dd>
                </div>
                {/* The part the law taxes, a first wash of the tax's colour; what is due, a deeper one. */}
                <div style={{ background: taxWash(line.taxCode, 0.05) }}>
                    <ChevronRight className="tax-line-step" aria-hidden="true" />
                    <dt>
                        {t((d) => d.pages.taxes.componentBase)}
                        {line.rateDecimal === null ? null : (
                            <span className="tax-line-rate">{formatPercent(Number(line.rateDecimal), locale)}</span>
                        )}
                    </dt>
                    <dd>{ron(line.taxableBaseMinor)}</dd>
                </div>
                <div
                    className="tax-line-due"
                    style={line.taxMinor === 0 ? undefined : { background: badge.background }}
                >
                    <ChevronRight className="tax-line-step" aria-hidden="true" />
                    <dt>{t((d) => d.pages.taxes.componentDue)}</dt>
                    <dd style={line.taxMinor === 0 ? undefined : { color: badge.color }}>{ron(line.taxMinor)}</dd>
                </div>
            </dl>

            {/* The rule's own words for what it concluded. A figure arriving with its reasoning is the point of
                this engine, so the reasoning stays — under the figures it explains. */}
            <p className="tax-line-why">
                <Info className="size-3.5 shrink-0" aria-hidden="true" />
                {t((d) => d.taxExplanations)[line.explanationKey] ?? line.explanationKey}
            </p>
        </article>
    );
}

/** A tax's name in the reader's language, falling back to its code so a new tax is never nameless. */
function taxName(taxCode: string, t: ReturnType<typeof useTranslation>['t']): string {
    switch (taxCode) {
        case 'CAS':
            return t((d) => d.pages.taxes.taxCasTitle);
        case 'CASS':
            return t((d) => d.pages.taxes.taxCassTitle);
        case 'INCOME_TAX':
            return t((d) => d.pages.taxes.taxIncomeTaxTitle);
        default:
            return taxCode;
    }
}

/**
 * A colour per tax, in a fixed order.
 *
 * Identity, not magnitude: these are three different obligations, paid separately, and a reader picks one out
 * of the summary by its hue. Shades of a single colour said "parts of one quantity", which is true of the total
 * and useless for telling pension from health at a glance.
 *
 * Fixed per tax rather than by rank, so a year where health exceeds income tax does not repaint both. The
 * tokens are the app's own, and the pairs clear the separation the chart guidance asks for in both themes.
 */
const TAX_TINTS: Record<string, [string, number]> = {
    INCOME_TAX: ['--primary', 0.9],
    CASS: ['--info', 0.85],
    CAS: ['--success', 0.8],
};

/** A tax's token and share-bar strength, with a neutral for one this screen has not been taught about. */
function tint(taxCode: string): [string, number] {
    return TAX_TINTS[taxCode] ?? ['--muted-foreground', 0.35];
}

/** A tax's colour for its mark's glyph. The ground comes from the stylesheet, as every other mark's does. */
function taxMarkStyle(taxCode: string): { color: string } {
    return { color: themeColor(tint(taxCode)[0]) };
}

/** A tax's hue held back to `alpha`, for a ground under its own figures. */
function taxWash(taxCode: string, alpha: number): string {
    return themeColor(tint(taxCode)[0], alpha);
}

/** A tax's colour as a badge: its hue for the text, the same hue held well back for the ground. */
function taxBadgeStyle(taxCode: string): { background: string; color: string } {
    return { background: taxWash(taxCode, 0.12), color: taxWash(taxCode, 1) };
}

/** A tax's colour for its share bar. */
function shareTint(taxCode: string): string {
    const [token, alpha] = tint(taxCode);

    return themeColor(token, alpha);
}

/**
 * Taxes — what a year's recorded income comes to.
 *
 * Replaces a placeholder that said the engine was blocked on a dataset. It no longer is: the parameters are
 * approved, three rules are registered, and this is the button that runs them.
 *
 * Every assessment it produces is a draft, which the status says plainly. The facts behind it are proposed —
 * they rest on how somebody categorised a bank line — and the rule versions are candidates until a person
 * approves them, so nothing here is fileable and the screen should not imply otherwise.
 */
export default function TaxesOverview(): JSX.Element {
    const { t, locale } = useTranslation();
    const subjectId = useActiveSubjectId();
    /** Remembered per taxpayer, as the reports screen remembers its period: a year chosen is a year being read. */
    const [year, setYear] = useRememberedState<string>('taxes.assessment.year', String(new Date().getFullYear()), {
        perSubject: true,
        isValid: (value: string) => /^\d{4}$/.test(value),
    });
    /**
     * What was found for a year, with the year it was found for.
     *
     * The pair rather than two states: whether the screen is still looking is *derived* from whether what it
     * holds is for the year now selected. Setting a loading flag inside the effect is a synchronous set during
     * render, and it also leaves a window where last year's figures are on screen under this year's heading.
     */
    const [loaded, setLoaded] = useState<{
        year: string;
        assessment: Assessment | null;
        years: number[];
    } | null>(null);
    const [working, setWorking] = useState(false);

    const assessment = loaded !== null && loaded.year === year ? loaded.assessment : null;
    // Split once: the cards take the lines that count, the fold the rest, and the fold's count is its length.
    const lines = splitByCounting(assessment?.lines ?? []);
    const loading = subjectId !== null && (loaded === null || loaded.year !== year);

    /*
     * The assessment already on file for this year.
     *
     * A draft is saved, so returning to the screen should show it rather than ask for it to be recomputed —
     * which would also replace it, making last week's figures unreachable by the act of looking for them.
     */
    useEffect(() => {
        if (subjectId === null) {
            return;
        }

        let current = true;

        void apiRequest(
            `/v1/subjects/${encodeURIComponent(subjectId)}/tax/assessments?fiscal_year=${encodeURIComponent(year)}`,
        )
            .then((text) => {
                if (current) {
                    // 204 and an empty body for a year never assessed: nothing is missing, it has not been
                    // done yet, and a screen that treats that as an error shows a failure instead of a button.
                    const body = obj(JSON.parse(text));

                    setLoaded({
                        year,
                        assessment: body.assessment === null ? null : parse(body.assessment),
                        years: (Array.isArray(body.years) ? body.years : []).filter(
                            (value): value is number => typeof value === 'number',
                        ),
                    });
                }
            })
            .catch(() => {
                if (current) {
                    setLoaded({ year, assessment: null, years: [] });
                }
            });

        return () => {
            current = false;
        };
    }, [subjectId, year]);

    /**
     * A year that has ended. 2026 cannot be final while income may still arrive in it. The server's list
     * leads with this year on Romania's calendar, so no clock here decides it.
     */
    const yearHasClosed = loaded?.years[0] !== undefined && Number(year) < loaded.years[0];

    /**
     * One request, one outcome, the same error handling.
     *
     * Three buttons do the same three things — ask the server, replace what is held, say so if it refused —
     * and three copies of that would be three places for a failure to be swallowed differently.
     */
    const run = async (path: string): Promise<void> => {
        if (subjectId === null) {
            return;
        }

        setWorking(true);

        try {
            // `apiRequest` already carries the step-up retry; wrapping it again would ask twice.
            const text = await apiRequest(`/v1/subjects/${encodeURIComponent(subjectId)}/tax/assessments${path}`, {
                method: 'POST',
                body: { fiscal_year: Number(year) },
            });

            const assessment = parse(JSON.parse(text));

            // Applied to what is held now, not to what was held at the click: another year chosen and loaded
            // meanwhile is kept, rather than replaced by an answer for a year no longer on screen.
            setLoaded((held) =>
                held !== null && held.year !== year ? held : { year, assessment, years: held?.years ?? [] },
            );
        } catch (cause: unknown) {
            reportApiFailure(cause, t);
        } finally {
            setWorking(false);
        }
    };

    /** The figures as a file. A download, so it is fetched as bytes rather than parsed. */
    const exportCsv = async (part: 'figures' | 'evidence'): Promise<void> => {
        if (subjectId === null) {
            return;
        }

        try {
            const blob = await apiRequestBinary(
                `/v1/subjects/${encodeURIComponent(subjectId)}/tax/assessments/export` +
                    `?fiscal_year=${encodeURIComponent(year)}&part=${part}`,
            );
            const url = URL.createObjectURL(blob);
            const link = window.document.createElement('a');

            link.href = url;
            link.download = `kern-${year}-${part}.csv`;
            link.click();

            window.setTimeout(() => {
                URL.revokeObjectURL(url);
            }, 0);
        } catch (cause: unknown) {
            reportApiFailure(cause, t);
        }
    };

    // A new calculation is the same request as the other two, at the collection itself.
    const assess = (): Promise<void> => run('');

    // While the server works the action says so, in every place it is offered.
    const assessLabel = working ? (
        <>
            <Loader2 className="size-3.5 animate-spin motion-reduce:animate-none" aria-hidden="true" />
            {t((d) => d.pages.taxes.assessing)}
        </>
    ) : (
        <>
            <Calculator className="size-3.5" aria-hidden="true" />
            {t((d) => d.pages.taxes.assess)}
        </>
    );

    return (
        <>
            <Page
                title={t((d) => d.pages.taxes.title)}
                lede={t((d) => d.pages.taxes.description)}
                filters={
                    <>
                        <PanelSelect
                            id="assess-year"
                            /* A year is four characters; left at its own width the control takes the row and
                               strands the button on the line below. `ctl-narrow` is a rule in the stylesheet
                               rather than a utility, because a utility loses to the trigger's own `width`. */
                            className="ctl-narrow"
                            value={year}
                            onValueChange={setYear}
                            icon={<CalendarDays className="size-3.5" aria-hidden="true" />}
                            // As the server offers them: in range, this year included, newest first.
                            options={(loaded?.years ?? []).map((value) => ({
                                value: String(value),
                                label: String(value),
                            }))}
                        />
                    </>
                }
                actions={
                    <>
                        {/*
                            Every action, side by side where there is room and in one menu where there is not.
                            At phone width three controls wrapped onto their own line and pushed the figures
                            below the fold.
                        */}
                        <div className="hidden items-center gap-2 sm:flex">
                            {/*
                                Disabled rather than unmounted while a year loads. Hiding them made the row
                                rebuild itself on every change of year — buttons vanishing and returning, the
                                ones beside them jumping sideways — which is a worse answer to "there is
                                nothing to export yet" than a control that is plainly not available.
                            */}
                            <PanelButton
                                disabled={loading || assessment === null}
                                onClick={() => {
                                    void exportCsv('figures');
                                }}
                            >
                                <Download className="size-3.5" aria-hidden="true" />
                                {t((d) => d.pages.taxes.exportFigures)}
                            </PanelButton>
                            <PanelButton
                                disabled={loading || assessment === null}
                                onClick={() => {
                                    void exportCsv('evidence');
                                }}
                            >
                                <Download className="size-3.5" aria-hidden="true" />
                                {t((d) => d.pages.taxes.exportEvidence)}
                            </PanelButton>

                            {/* Disabled on a final year rather than removed, for the same reason: the engine
                                refuses to recompute one, and the row should not rearrange itself to say so. */}
                            <PanelButton
                                primary
                                disabled={working || loading || subjectId === null || assessment?.status === 'FINAL'}
                                onClick={() => {
                                    void assess();
                                }}
                            >
                                {assessLabel}
                            </PanelButton>
                        </div>

                        {/*
                            Hidden by a wrapper, not by `sm:hidden` on the control: `.shell-control` sets its
                            own `display`, and a Tailwind utility sits in `@layer utilities` where an unlayered
                            rule outranks it — so the class was on the button and the menu showed everywhere.
                        */}
                        <div className="sm:hidden">
                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <button
                                        type="button"
                                        className="shell-control"
                                        aria-label={t((d) => d.pages.taxes.actionsMenu)}
                                    >
                                        <EllipsisVertical className="size-4" aria-hidden="true" />
                                    </button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="end" className="w-52">
                                    <DropdownMenuItem
                                        disabled={
                                            working || loading || subjectId === null || assessment?.status === 'FINAL'
                                        }
                                        onSelect={() => {
                                            void assess();
                                        }}
                                    >
                                        {assessLabel}
                                    </DropdownMenuItem>
                                    <DropdownMenuItem
                                        disabled={loading || assessment === null}
                                        onSelect={() => {
                                            void exportCsv('figures');
                                        }}
                                    >
                                        <Download className="size-3.5" aria-hidden="true" />
                                        {t((d) => d.pages.taxes.exportFigures)}
                                    </DropdownMenuItem>
                                    <DropdownMenuItem
                                        disabled={loading || assessment === null}
                                        onSelect={() => {
                                            void exportCsv('evidence');
                                        }}
                                    >
                                        <Download className="size-3.5" aria-hidden="true" />
                                        {t((d) => d.pages.taxes.exportEvidence)}
                                    </DropdownMenuItem>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        </div>
                    </>
                }
            >
                {/* What is on screen stays readable but plainly stale while a new figure is being worked out, so a
                    click visibly did something; `aria-busy` says the same to a screen reader. The cards inside keep
                    the page's own stacking, which spaces only its direct children. */}
                {/* Said once to a screen reader, which does not see the dimming or the button's new words. */}
                <span className="sr-only" role="status">
                    {working ? t((d) => d.pages.taxes.assessing) : ''}
                </span>
                <div
                    aria-busy={working}
                    className={`page-stack transition-[opacity,filter] duration-200 motion-reduce:transition-none ${working ? 'pointer-events-none opacity-60 blur-[1px]' : ''}`}
                >
                    {loading ? (
                        <p className="note">{t((d) => d.pages.taxes.loadingSaved)}</p>
                    ) : assessment === null ? (
                        /* The action is inside the empty state, not only in the page's head: somebody who has
                       nothing on screen should not have to find the one control that changes that. */
                        <Panel title={t((d) => d.pages.taxes.breakdownTitle)} icon={<Receipt className="size-4" />}>
                            <TaxMascotEmpty
                                kicker={t((d) => d.pages.taxes.mascotKicker).replace('{year}', year)}
                                title={t((d) => d.pages.taxes.emptyTitle).replace('{year}', year)}
                                description={t((d) => d.pages.taxes.emptyHint)}
                                idleLines={[
                                    t((d) => d.pages.taxes.mascotBubbleOne),
                                    t((d) => d.pages.taxes.mascotBubbleTwo),
                                    t((d) => d.pages.taxes.mascotBubbleThree),
                                ]}
                                hoverLine={t((d) => d.pages.taxes.mascotHover)}
                                action={
                                    <PanelButton
                                        primary
                                        disabled={working || subjectId === null}
                                        onClick={() => {
                                            void assess();
                                        }}
                                    >
                                        {assessLabel}
                                    </PanelButton>
                                }
                            />
                        </Panel>
                    ) : (
                        <>
                            {/*
                            Three figures in one row, the bill first and widest. Auto-fit below that width, so
                            the tiles choose their own columns rather than meeting a breakpoint I guessed.
                        */}
                            <div className="grid grid-cols-[repeat(auto-fit,minmax(14rem,1fr))] gap-3 lg:grid-cols-[1.45fr_1fr_1fr]">
                                <section className="stat-primary shadow-float rounded-xl border p-5">
                                    <div className="flex items-center gap-2.5 text-xs">
                                        <IconBadge tone="brand">
                                            <Receipt className="size-4" />
                                        </IconBadge>
                                        {t((d) => d.pages.taxes.totalOwedLabel)}
                                    </div>
                                    {/*
                                    Shortened, with the exact figure in the app's own tooltip rather than a
                                    `title`: a native tooltip is unstyled, takes a second to appear and never
                                    shows on a touch screen, which is three ways for the real number to be
                                    unreachable. The one place here an amount owed is abbreviated — it is the
                                    headline, and the breakdown below states it exactly.
                                */}
                                    <Tooltip>
                                        <TooltipTrigger asChild>
                                            <div
                                                className="stat-value-lead mt-4 w-fit cursor-default"
                                                aria-label={formatAmount(
                                                    assessment.totalOwedMinor / 100,
                                                    'RON',
                                                    locale,
                                                )}
                                            >
                                                {formatCompact(assessment.totalOwedMinor / 100, locale)} RON
                                            </div>
                                        </TooltipTrigger>
                                        <TooltipContent side="bottom">
                                            {formatAmount(assessment.totalOwedMinor / 100, 'RON', locale)}
                                        </TooltipContent>
                                    </Tooltip>
                                    <div className="note mt-1">
                                        {assessment.status === 'FINAL'
                                            ? t((d) => d.pages.taxes.statusFinal)
                                            : t((d) => d.pages.taxes.statusDraft)}
                                        {assessment.computedAt === null
                                            ? null
                                            : ` · ${t((d) => d.pages.taxes.computedAt).replace(
                                                  '{when}',
                                                  formatDateTime(assessment.computedAt, locale),
                                              )}`}
                                    </div>
                                </section>

                                <Kpi
                                    tone="info"
                                    icon={<Wallet className="size-4" />}
                                    label={t((d) => d.pages.taxes.incomeAssessed)}
                                    value={`${formatCompact(assessment.incomeAssessedMinor / 100, locale)} RON`}
                                    sub={`${String(assessment.fiscalYear)} · ${String(assessment.lines.length)} ${t((d) => d.pages.taxes.rulesApplied)}`}
                                />
                                {/*
                                The status, and the one act its state allows. A draft on a closed year can be
                                made final; a final can be unlocked; a draft on a year still running can be
                                neither, and says why rather than showing a button that refuses.
                            */}
                                <section className="border-border bg-card shadow-hair flex flex-col rounded-xl border p-4">
                                    {/* The act sits on the label's line, where a reader is already looking at
                                    what the year's state is — not under a paragraph explaining it. */}
                                    <div className="flex items-center gap-2.5">
                                        <IconBadge tone={assessment.status === 'FINAL' ? 'success' : 'amber'}>
                                            <FileText className="size-4" />
                                        </IconBadge>
                                        <span className="text-muted-foreground text-xs">
                                            {t((d) => d.pages.taxes.assessmentStatus)}
                                        </span>

                                        {assessment.status === 'FINAL' ? (
                                            <PanelButton
                                                className="ml-auto"
                                                disabled={working}
                                                onClick={() => {
                                                    void run('/unlock');
                                                }}
                                            >
                                                <LockOpen className="size-3.5" aria-hidden="true" />
                                                {t((d) => d.pages.taxes.unlock)}
                                            </PanelButton>
                                        ) : yearHasClosed ? (
                                            <PanelButton
                                                className="ml-auto"
                                                disabled={working}
                                                onClick={() => {
                                                    void run('/final');
                                                }}
                                            >
                                                <Lock className="size-3.5" aria-hidden="true" />
                                                {t((d) => d.pages.taxes.markFinal)}
                                            </PanelButton>
                                        ) : null}
                                    </div>

                                    <div className="mt-3 text-xl font-bold tracking-tight">
                                        {assessment.status === 'FINAL'
                                            ? t((d) => d.pages.taxes.statusFinal)
                                            : t((d) => d.pages.taxes.statusDraft)}
                                    </div>

                                    <p className="note mt-1">
                                        {assessment.status === 'FINAL'
                                            ? t((d) => d.pages.taxes.finalHint)
                                            : yearHasClosed
                                              ? t((d) => d.pages.taxes.draftHint)
                                              : t((d) => d.pages.taxes.yearStillOpen).replace('{year}', year)}
                                    </p>
                                </section>
                            </div>

                            {/* A year with no assessable income would otherwise render three cards of zeroes,
                            which reads as a failure rather than as an answer. */}
                            {assessment.totalOwedMinor === 0 && assessment.incomeAssessedMinor === 0 ? (
                                <p className="note">{t((d) => d.pages.taxes.nothingOwed)}</p>
                            ) : null}

                            {/*
                            The figures left, what explains them right. Siblings in a grid rather than nested —
                            a card inside a card draws three borders around one fact — and one column below the
                            width where a sidebar would be narrower than the sentences in it.
                        */}
                            <div className="grid items-start gap-4 xl:grid-cols-[1.7fr_1fr]">
                                <div className="flex min-w-0 flex-col gap-4">
                                    {/*
                                    The bill first, one row a tax with its share, then only the lines that read
                                    some income or owe something, each as a card. Lines that checked and found
                                    nothing fold away at the end: they are still worth knowing were checked,
                                    not worth a row of zeros each.
                                */}
                                    <Panel
                                        title={t((d) => d.pages.taxes.breakdownTitle)}
                                        description={t((d) => d.pages.taxes.breakdownHint)}
                                        icon={<Receipt className="size-4" />}
                                        aside={
                                            assessment.totalOwedMinor === 0 ? (
                                                <Status tone="ok">{t((d) => d.pages.taxes.nothingDue)}</Status>
                                            ) : (
                                                <Status tone="warn">
                                                    {t((d) => d.pages.taxes.amountDue).replace(
                                                        '{amount}',
                                                        formatAmount(assessment.totalOwedMinor / 100, 'RON', locale),
                                                    )}
                                                </Status>
                                            )
                                        }
                                    >
                                        <div className="tax-summary">
                                            {taxesInOrder(assessment.lines, assessment.totals).map((group) => {
                                                const share = assessment.composition.find(
                                                    (slice) => slice.taxCode === group.taxCode,
                                                )?.share;

                                                return (
                                                    <div className="tax-summary-row" key={group.taxCode}>
                                                        <span
                                                            className="tax-group-mark"
                                                            style={taxMarkStyle(group.taxCode)}
                                                            aria-hidden="true"
                                                        >
                                                            {taxIcon(group.taxCode)}
                                                        </span>
                                                        <div className="min-w-0 flex-1">
                                                            <p className="text-xs font-semibold">
                                                                {taxName(group.taxCode, t)}
                                                            </p>
                                                            {/* Its part of the bill, drawn: what the ring used
                                                            to show, without a chart for three numbers. */}
                                                            <div className="tax-share" aria-hidden="true">
                                                                <span
                                                                    style={{
                                                                        width: `${String(Number(share ?? '0') * 100)}%`,
                                                                        background: shareTint(group.taxCode),
                                                                    }}
                                                                />
                                                            </div>
                                                        </div>
                                                        {share === undefined ? null : (
                                                            <span className="note tabular-nums">
                                                                {formatPercent(Number(share), locale)}
                                                            </span>
                                                        )}
                                                        <span
                                                            className={
                                                                group.totalMinor === 0
                                                                    ? 'money-badge money-badge-nil'
                                                                    : 'money-badge'
                                                            }
                                                            style={
                                                                group.totalMinor === 0
                                                                    ? undefined
                                                                    : taxBadgeStyle(group.taxCode)
                                                            }
                                                        >
                                                            {formatAmount(group.totalMinor / 100, 'RON', locale)}
                                                        </span>
                                                    </div>
                                                );
                                            })}
                                            <div className="tax-summary-total">
                                                <span>{t((d) => d.pages.taxes.totalOwedLabel)}</span>
                                                <span className="tabular-nums">
                                                    {formatAmount(assessment.totalOwedMinor / 100, 'RON', locale)}
                                                </span>
                                            </div>
                                        </div>

                                        {lines.counting.map((line) => (
                                            <TaxLineCard key={`${line.taxCode}-${line.categoryCode}`} line={line} />
                                        ))}

                                        {lines.quiet.length > 0 ? (
                                            <details className="tax-quiet">
                                                <summary>
                                                    <Layers className="size-3.5" aria-hidden="true" />
                                                    {t((d) => d.pages.taxes.otherRules)}
                                                    <span className="tax-quiet-count">{lines.quiet.length}</span>
                                                    <ChevronDown
                                                        className="tax-quiet-chevron size-3.5"
                                                        aria-hidden="true"
                                                    />
                                                </summary>
                                                <ul>
                                                    {lines.quiet.map((line) => (
                                                        <li key={`${line.taxCode}-${line.categoryCode}`}>
                                                            <div className="min-w-0">
                                                                <p className="text-xs font-medium">
                                                                    {componentName(line.taxCode, line.categoryCode, t)}
                                                                </p>
                                                                <p className="note">{taxName(line.taxCode, t)}</p>
                                                            </div>
                                                            <span className="money-badge money-badge-nil">
                                                                {formatAmount(line.taxMinor / 100, 'RON', locale)}
                                                            </span>
                                                        </li>
                                                    ))}
                                                </ul>
                                            </details>
                                        ) : null}
                                    </Panel>
                                </div>

                                <div className="flex min-w-0 flex-col gap-4">
                                    <PaymentDue
                                        year={assessment.fiscalYear}
                                        totalOwedMinor={assessment.totalOwedMinor}
                                    />

                                    {/* What a figure here does not yet account for. Each is a heading and the
                                    reason it matters, because "no deductible expenses are recorded" is not a
                                    caveat somebody acts on without being told what it means for them. */}
                                    <Panel
                                        title={t((d) => d.pages.taxes.beforeFinalising)}
                                        icon={<TriangleAlert className="size-4" />}
                                    >
                                        {[
                                            {
                                                icon: <Wallet className="size-3.5" aria-hidden="true" />,
                                                title: t((d) => d.pages.taxes.checkExpensesTitle),
                                                body: t((d) => d.pages.taxes.caveatExpenses),
                                            },
                                            {
                                                icon: <Tags className="size-3.5" aria-hidden="true" />,
                                                title: t((d) => d.pages.taxes.checkCategoriesTitle),
                                                body: t((d) => d.pages.taxes.caveatCategorisation),
                                            },
                                            {
                                                icon: <FileText className="size-3.5" aria-hidden="true" />,
                                                title: t((d) => d.pages.taxes.checkFilingTitle),
                                                body: t((d) => d.pages.taxes.caveatNotFiling),
                                            },
                                        ].map((check) => (
                                            <div className="tax-check" key={check.title}>
                                                <span className="tax-check-mark">{check.icon}</span>
                                                <div className="min-w-0">
                                                    <p className="text-xs font-semibold">{check.title}</p>
                                                    <p className="note mt-0.5">{check.body}</p>
                                                </div>
                                            </div>
                                        ))}
                                    </Panel>
                                </div>
                            </div>

                            {/* The whole year's income by who paid it, once for every line above — one table
                            rather than one under each line, which repeated a payer under every tax it fed. */}
                            {subjectId === null || assessment.incomeAssessedMinor === 0 ? null : (
                                <IncomeSources
                                    subjectId={subjectId}
                                    year={assessment.fiscalYear}
                                    assessmentId={assessment.id}
                                />
                            )}
                        </>
                    )}
                </div>
            </Page>
        </>
    );
}
