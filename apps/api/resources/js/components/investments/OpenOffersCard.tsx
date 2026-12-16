import { Link, router } from '@inertiajs/react';
import { ArrowRight, Landmark } from 'lucide-react';
import { useEffect, useState, type JSX } from 'react';
import { listOpenOffers } from '../../api/investmentsApi';
import { useTranslation } from '../../i18n';
import type { Dictionary } from '../../i18n/dictionary';
import { formatDate, toISODate } from '../../lib/format';
import { cn } from '../../lib/utils';
import type { Instrument } from '../../types/investments';
import { Panel, PanelButton, Pill } from '../panel';

const MARKET_PATH = '/investments';

const DAY_MS = 86_400_000;

type Words = Dictionary['pages']['walletOverview']['offers'];

/**
 * The government bonds a person can subscribe today, from the subscription period their order sets —
 * not "on offer", which runs on to the issue date after the subscriptions close. Nothing at all when
 * none can be, or when they could not be loaded: a card that says "none open" between rounds, most of
 * the year, would only be in the way.
 *
 * A round a programme — Fidelis and Tezaur run their own, on windows of their own, a Tezaur one open for
 * weeks — each with its window, then its issues a currency a column, a leu coupon and a euro one not
 * being compared, the highest of each in green. A programme's name heads its round only when two are
 * open at once; alone, the card's title says enough.
 */
export function OpenOffersCard(): JSX.Element | null {
    const { t, locale } = useTranslation();
    const words = t((d) => d.pages.walletOverview.offers);
    const [offers, setOffers] = useState<Instrument[]>([]);

    useEffect(() => {
        let active = true;

        listOpenOffers().then(
            (loaded) => {
                if (active) {
                    setOffers(loaded);
                }
            },
            () => {
                if (active) {
                    setOffers([]);
                }
            },
        );

        return () => {
            active = false;
        };
    }, []);

    const programmes = [...new Set(offers.map((offer) => offer.programme ?? ''))].sort();

    if (offers.length === 0) {
        return null;
    }

    return (
        <Panel
            title={words.title}
            description={
                offers.length === 1 ? words.availableOne : words.available.replace('{count}', String(offers.length))
            }
            icon={<Landmark className="size-4" />}
            footActions={
                <PanelButton
                    onClick={() => {
                        router.visit(MARKET_PATH);
                    }}
                >
                    {words.all}
                    <ArrowRight className="size-3.5" aria-hidden="true" />
                </PanelButton>
            }
            aside={
                <Pill className="bg-success/10 text-success">
                    <span className="bg-success size-1.5 rounded-full" aria-hidden="true" />
                    {words.open}
                </Pill>
            }
        >
            <div className="grid gap-6">
                {programmes.map((programme) => (
                    <Round
                        key={programme}
                        {...(programmes.length > 1 ? { label: programme } : {})}
                        offers={offers.filter((offer) => (offer.programme ?? '') === programme)}
                        words={words}
                        locale={locale}
                    />
                ))}
            </div>
        </Panel>
    );
}

/** One programme's round: its window, then its issues a currency a column. */
function Round(props: { label?: string; offers: Instrument[]; words: Words; locale: string }): JSX.Element | null {
    const { label, offers, words, locale } = props;
    const opens = earliest(offers.map((offer) => offer.offerStartsOn));
    const closes = earliest(offers.map((offer) => offer.offerEndsOn));

    if (opens === null || closes === null) {
        return null;
    }

    const issued = earliest(offers.map((offer) => offer.issueDate));
    const currencies = [...new Set(offers.map((offer) => offer.currency))].sort();

    return (
        <section>
            {label === undefined ? null : <h3 className="eyebrow mb-2.5">{label}</h3>}
            <Window opens={opens} closes={closes} issued={issued} words={words} locale={locale} />
            <div className={cn('mt-5 grid gap-y-6', currencies.length > 1 && 'lg:grid-cols-2 lg:gap-x-10')}>
                {currencies.map((currency) => (
                    <Currency
                        key={currency}
                        currency={currency}
                        issues={offers.filter((offer) => offer.currency === currency)}
                        words={words}
                        locale={locale}
                    />
                ))}
            </div>
        </section>
    );
}

/**
 * The round's days as a slim track, a segment a day, those gone filled; under it its first and last day.
 * Beside it what counts most — the days left — and, quieter, the day the bonds are issued.
 */
function Window(props: {
    opens: string;
    closes: string;
    issued: string | null;
    words: Words;
    locale: string;
}): JSX.Element {
    const { opens, closes, issued, words, locale } = props;
    const today = toISODate(new Date());
    const total = Math.max(1, daysBetween(opens, closes) + 1);
    const gone = Math.min(total, Math.max(0, daysBetween(opens, today) + 1));
    const left = daysBetween(today, closes);
    const day = (iso: string): string => shortDay(iso, locale);

    return (
        <div className="bg-muted/40 flex flex-col gap-3 rounded-lg px-4 py-3 sm:flex-row sm:items-center sm:gap-8">
            <div className="min-w-0 flex-1">
                <div
                    className="flex gap-1"
                    role="progressbar"
                    aria-valuemin={0}
                    aria-valuemax={total}
                    aria-valuenow={gone}
                    aria-label={`${day(opens)} – ${day(closes)}`}
                >
                    {Array.from({ length: total }, (_, index) => (
                        <span
                            key={index}
                            className={cn('h-1.5 flex-1 rounded-full', index < gone ? 'bg-success' : 'bg-border')}
                        />
                    ))}
                </div>
                <div className="note mt-1.5 flex justify-between tabular-nums">
                    <span>{day(opens)}</span>
                    <span>{day(closes)}</span>
                </div>
            </div>
            <div className="sm:border-border shrink-0 sm:border-l sm:pl-6 sm:text-right">
                <div className="text-success text-sm font-semibold tabular-nums">
                    {left <= 0
                        ? words.lastDay
                        : left === 1
                          ? words.oneDayLeft
                          : words.daysLeft.replace('{days}', String(left))}
                </div>
                {issued === null ? null : (
                    <div className="note">{words.issued.replace('{date}', formatDate(issued, locale))}</div>
                )}
            </div>
        </div>
    );
}

/** One currency's issues, soonest maturity first, the highest coupon in green — every one that has it. */
function Currency(props: { currency: string; issues: Instrument[]; words: Words; locale: string }): JSX.Element {
    const { currency, words, locale } = props;
    const issues = [...props.issues].sort(
        (a, b) =>
            (a.maturityDate ?? '').localeCompare(b.maturityDate ?? '') ||
            (a.symbol ?? a.issueCode ?? '').localeCompare(b.symbol ?? b.issueCode ?? ''),
    );
    const top = Math.max(
        ...issues.map((offer) => Number(offer.ratePercent ?? Number.NaN)).filter((rate) => !Number.isNaN(rate)),
    );

    return (
        <section>
            <div className="flex items-baseline gap-2">
                <h3 className="text-sm font-semibold">{currency}</h3>
                <span className="note">
                    {issues.length === 1 ? words.issuesOne : words.issues.replace('{count}', String(issues.length))}
                </span>
            </div>
            <table className="mt-2 w-full text-sm">
                <thead>
                    <tr className="eyebrow border-border border-b text-left">
                        <th className="pb-1.5 font-medium">{words.termHead}</th>
                        <th className="pb-1.5 font-medium">{words.bond}</th>
                        <th className="pb-1.5 text-right font-medium">{words.coupon}</th>
                    </tr>
                </thead>
                <tbody className="divide-border/60 divide-y">
                    {issues.map((offer) => {
                        const years =
                            offer.issueDate === null || offer.maturityDate === null
                                ? null
                                : Math.round(daysBetween(offer.issueDate, offer.maturityDate) / 365.25);
                        const best = Number(offer.ratePercent) === top;

                        return (
                            <tr key={offer.id}>
                                <td className="w-0 py-2 pr-4">
                                    {years === null ? null : (
                                        <span className="bg-muted text-muted-foreground inline-block min-w-11 rounded-md px-1.5 py-0.5 text-center text-xs font-medium whitespace-nowrap tabular-nums">
                                            {words.term.replace('{years}', String(years))}
                                        </span>
                                    )}
                                </td>
                                <td className="py-2">
                                    <Link href={`${MARKET_PATH}/${offer.id}`} className="font-medium hover:underline">
                                        {offer.symbol ?? offer.issueCode ?? offer.name}
                                    </Link>
                                    {offer.maturityDate === null ? null : (
                                        <span className="note ml-2">{formatDate(offer.maturityDate, locale)}</span>
                                    )}
                                </td>
                                <td className="py-2 text-right font-semibold tabular-nums">
                                    {/* The colour on the figure, not the cell: a table's cells take
                                        their colour from the table's own rules. */}
                                    {offer.ratePercent === null ? null : (
                                        <span className={cn(best && 'text-success')}>{`${offer.ratePercent}%`}</span>
                                    )}
                                </td>
                            </tr>
                        );
                    })}
                </tbody>
            </table>
        </section>
    );
}

/** "15 Dec": a day of the round, in the reader's language. */
function shortDay(iso: string, locale: string): string {
    try {
        return new Intl.DateTimeFormat(locale, { day: 'numeric', month: 'short', timeZone: 'UTC' }).format(
            new Date(`${iso}T00:00:00Z`),
        );
    } catch {
        return iso;
    }
}

/** The earliest of these days, or none. */
function earliest(days: (string | null)[]): string | null {
    return days.filter((day) => day !== null).sort()[0] ?? null;
}

function daysBetween(from: string, to: string): number {
    return Math.round((Date.parse(`${to}T00:00:00Z`) - Date.parse(`${from}T00:00:00Z`)) / DAY_MS);
}
