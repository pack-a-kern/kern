import { type JSX } from 'react';
import { usePage } from '@inertiajs/react';
import { CalendarClock, Hourglass } from 'lucide-react';
import { Panel } from '../panel';
import { useTranslation } from '../../i18n';
import { formatAmount, formatDate } from '../../lib/format';
import { parseFilingDeadline } from '../../types/fiscalParameters';

/** Inside the last month the day is close enough to be the thing to act on. */
const NEAR_DAYS = 30;

/**
 * When the year's bill is paid, beside the breakdown: what it comes to, the Declarația unică it goes on and
 * that form's day, from the same law-approved deadline the sidebar counts down to (`filingDeadline`).
 *
 * The day only for the year it belongs to. An earlier year says its day has passed; a year the deadline does not
 * cover yet says nothing about a date, rather than one made up.
 */
export function PaymentDue({ year, totalOwedMinor }: { year: number; totalOwedMinor: number }): JSX.Element {
    const { t, locale } = useTranslation();
    const words = t((d) => d.pages.taxes.payment);
    const deadline = parseFilingDeadline(usePage().props.filingDeadline);

    return (
        <Panel title={words.title} icon={<CalendarClock className="size-4" />}>
            {totalOwedMinor === 0 ? (
                <p className="text-success text-sm font-semibold">{words.nothing.replace('{year}', String(year))}</p>
            ) : (
                <p className="stat-value text-warning tabular-nums">
                    {formatAmount(totalOwedMinor / 100, 'RON', locale)}
                </p>
            )}

            {deadline !== null && deadline.incomeYear === year ? (
                <div className="payment-due">
                    <span className="tax-group-mark" aria-hidden="true">
                        <CalendarClock className="size-4" />
                    </span>
                    <div className="min-w-0 flex-1">
                        <p className="text-xs font-semibold">
                            {t((d) => d.shell.declarationFor).replace('{year}', String(year))}
                        </p>
                        <p className="note">
                            {t((d) => d.shell.dueOn).replace('{date}', formatDate(deadline.dueOn, locale))}
                        </p>
                    </div>
                    <span className={deadline.daysLeft <= NEAR_DAYS ? 'payment-due-days is-near' : 'payment-due-days'}>
                        <Hourglass className="size-3" aria-hidden="true" />
                        {deadline.daysLeft === 0
                            ? t((d) => d.shell.dueToday)
                            : t((d) => d.shell.daysLeft).replace('{days}', String(deadline.daysLeft))}
                    </span>
                </div>
            ) : deadline !== null && year < deadline.incomeYear ? (
                <p className="note mt-3">{words.passed.replace('{year}', String(year))}</p>
            ) : null}

            <p className="note mt-3">{words.together}</p>
        </Panel>
    );
}
