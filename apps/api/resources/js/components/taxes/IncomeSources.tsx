import { useEffect, useState, type JSX } from 'react';
import { useTranslation } from '../../i18n';
import { formatAmount } from '../../lib/format';
import { apiRequest } from '../../lib/http';
import {
    groupIncomeSources,
    parseIncomeSources,
    type IncomeSource,
    type IncomeSourcesAnswer,
} from '../../lib/incomeSources';

/**
 * What a tax line's income is made of — who paid it, as what, into which account — as a small table under the
 * line. Shown up front: the figure above it is the question, and this is its answer.
 */
export function IncomeSources({
    subjectId,
    year,
    taxCode,
    categoryCode,
}: {
    subjectId: string;
    year: number;
    taxCode: string;
    categoryCode: string;
}): JSX.Element {
    const { t, locale } = useTranslation();
    const words = t((d) => d.pages.taxes.sources);
    const categories = t((d) => d.pages.walletTransactions.categories);
    // Kept with the question it answers, so another year's table is never shown under this year's line while
    // the new one loads.
    const asked = `${subjectId}/${String(year)}/${taxCode}/${categoryCode}`;
    const [loaded, setLoaded] = useState<{ asked: string; answer: IncomeSourcesAnswer | 'failed' } | null>(null);
    const answer = loaded?.asked === asked ? loaded.answer : undefined;

    useEffect(() => {
        let current = true;
        const query = new URLSearchParams({
            fiscal_year: String(year),
            tax_code: taxCode,
            category_code: categoryCode,
        });

        void apiRequest(`/v1/subjects/${encodeURIComponent(subjectId)}/tax/assessments/sources?${query.toString()}`)
            .then((text) => {
                if (current) {
                    setLoaded({ asked, answer: parseIncomeSources(JSON.parse(text)) });
                }
            })
            .catch(() => {
                if (current) {
                    setLoaded({ asked, answer: 'failed' });
                }
            });

        return () => {
            current = false;
        };
    }, [asked, subjectId, year, taxCode, categoryCode]);

    if (answer === undefined) {
        return <p className="note basis-full">…</p>;
    }

    if (answer === 'failed' || answer === null) {
        return <p className="note basis-full">{answer === null ? words.recalculate : words.failed}</p>;
    }

    const ron = (minor: number): string => formatAmount(minor / 100, 'RON', locale);
    const kind = (source: IncomeSource): string => categories[source.categoryCode] ?? source.categoryCode;
    const payments = (count: number): string =>
        count === 1 ? words.paymentsOne : words.payments.replace('{count}', String(count));

    // An account is named only when it is not the general one: nearly everything lands there, and a column of
    // the same word is noise. A broker or a savings account is worth the words.
    const into = (source: IncomeSource): string | null =>
        source.accountName === null || source.accountKind === 'GENERAL' || source.accountName === ''
            ? null
            : source.accountName;

    const rows = groupIncomeSources(answer.sources).flatMap((group) => group.sources);
    const total = rows.reduce((sum, source) => sum + source.ronMinor, 0);

    return (
        <div className="income-table-wrap basis-full">
            <table className="income-table">
                <thead>
                    <tr>
                        <th>{words.paidBy}</th>
                        <th className="max-sm:hidden">{words.kind}</th>
                        <th className="max-sm:hidden">{words.count}</th>
                        <th className="text-right">{words.amount}</th>
                    </tr>
                </thead>
                <tbody>
                    {rows.map((source, index) => (
                        <tr
                            key={`${source.categoryCode}-${source.payer ?? ''}-${source.accountName ?? ''}-${String(index)}`}
                        >
                            <td>
                                <span className="font-medium break-words">
                                    {source.accountName === null ? (
                                        <span className="text-muted-foreground">{words.notInLedger}</span>
                                    ) : (
                                        (source.payer ?? <span className="text-muted-foreground">{words.noPayer}</span>)
                                    )}
                                </span>
                                {into(source) === null ? null : <span className="note block">{into(source)}</span>}
                                {/* On a phone the kind and the count fold under the name: four columns do not fit. */}
                                <span className="note block sm:hidden">
                                    {kind(source)} · {payments(source.count)}
                                </span>
                            </td>
                            <td className="text-muted-foreground max-sm:hidden">{kind(source)}</td>
                            <td className="text-muted-foreground whitespace-nowrap tabular-nums max-sm:hidden">
                                {source.count}
                            </td>
                            <td className="text-right font-semibold whitespace-nowrap tabular-nums">
                                {ron(source.ronMinor)}
                            </td>
                        </tr>
                    ))}
                </tbody>
                <tfoot>
                    <tr>
                        <td className="font-semibold">{words.total}</td>
                        <td className="max-sm:hidden" />
                        <td className="max-sm:hidden" />
                        <td className="text-right font-semibold whitespace-nowrap tabular-nums">{ron(total)}</td>
                    </tr>
                </tfoot>
            </table>
        </div>
    );
}
