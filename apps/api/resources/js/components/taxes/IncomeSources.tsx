import { useEffect, useState, type JSX } from 'react';
import { ListTree } from 'lucide-react';
import { Panel } from '../panel';
import { useTranslation } from '../../i18n';
import { formatAmount } from '../../lib/format';
import { apiRequest } from '../../lib/http';
import {
    groupIncomeSources,
    parseIncomeSources,
    type IncomeSource,
    type IncomeSourcesAnswer,
} from '../../lib/incomeSources';
import { TransactionsCount } from '../TransactionsCount';
import { COUNTERPARTY_MAX, type TransactionLink } from '../../lib/transactionLink';

/**
 * What the year's assessed income is made of — who paid it, as what, into which account — as one table under
 * the breakdown. Once for the year rather than under each line: rent feeds both the income tax and the health
 * contribution, and a table per line named the same payer twice.
 */
export function IncomeSources({
    subjectId,
    year,
    assessmentId,
}: {
    subjectId: string;
    year: number;
    /** The calculation the table belongs to: a new one asks again, since the sources are read from it. */
    assessmentId: string;
}): JSX.Element {
    const { t, locale } = useTranslation();
    const words = t((d) => d.pages.taxes.sources);
    const categories = t((d) => d.pages.walletTransactions.categories);
    // Kept with the question it answers, so another year's table — or the last calculation's — is never shown
    // under this one's figures while the new one loads.
    const asked = `${subjectId}/${String(year)}/${assessmentId}`;
    const [loaded, setLoaded] = useState<{ asked: string; answer: IncomeSourcesAnswer | 'failed' } | null>(null);
    const answer = loaded?.asked === asked ? loaded.answer : undefined;

    useEffect(() => {
        let current = true;

        void apiRequest(
            `/v1/subjects/${encodeURIComponent(subjectId)}/tax/assessments/sources?fiscal_year=${String(year)}`,
        )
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
    }, [asked, subjectId, year]);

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

    // The year's transactions behind a row — its account, kind and payer — only where the list can show exactly
    // those. It cannot narrow to one bond or share, so a row without a payer keeps a plain count: its link
    // would open every payer-less payment of that kind into the account, not the ones counted here. Nor a payer
    // longer than the list's search takes: the link would arrive without it.
    const linkTo = (source: IncomeSource): TransactionLink | null =>
        source.accountId === null || source.payer === null || source.payer.length > COUNTERPARTY_MAX
            ? null
            : {
                  from: `${String(year)}-01-01`,
                  to: `${String(year)}-12-31`,
                  account: source.accountId,
                  category: source.categoryCode,
                  counterparty: source.payer,
              };

    const rows =
        answer === undefined || answer === 'failed' || answer === null
            ? []
            : groupIncomeSources(answer.sources).flatMap((group) => group.sources);
    const count = rows.reduce((sum, source) => sum + source.count, 0);

    return (
        <Panel
            title={words.title}
            description={rows.length === 0 ? words.hint : payments(count)}
            icon={<ListTree className="size-4" />}
        >
            {answer === undefined ? (
                <p className="note">…</p>
            ) : answer === 'failed' || answer === null ? (
                <p className="note">{answer === null ? words.recalculate : words.failed}</p>
            ) : (
                <div className="income-table-wrap">
                    <table className="income-table">
                        <thead>
                            <tr>
                                <th>{words.paidBy}</th>
                                <th className="max-sm:hidden">{words.kind}</th>
                                <th className="text-right max-sm:hidden">{words.count}</th>
                                <th className="text-right">{words.amount}</th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((source, index) => {
                                const link = linkTo(source);

                                return (
                                    <tr
                                        key={`${source.categoryCode}-${source.payer ?? ''}-${source.accountName ?? ''}-${String(index)}`}
                                    >
                                        <td>
                                            <span className="font-medium break-words">
                                                {source.accountName === null ? (
                                                    <span className="text-muted-foreground">{words.notInLedger}</span>
                                                ) : (
                                                    (source.payer ??
                                                    source.instrument ?? (
                                                        <span className="text-muted-foreground">{words.noPayer}</span>
                                                    ))
                                                )}
                                            </span>
                                            {into(source) === null ? null : (
                                                <span className="note block">{into(source)}</span>
                                            )}
                                            {/* On a phone the kind and the count fold under the name: four columns
                                            do not fit. */}
                                            <span className="note block sm:hidden">
                                                {kind(source)} · {payments(source.count)}
                                            </span>
                                        </td>
                                        <td className="max-sm:hidden">
                                            <span className="income-kind" data-kind={source.categoryCode}>
                                                {kind(source)}
                                            </span>
                                        </td>
                                        <td className="text-muted-foreground text-right whitespace-nowrap tabular-nums max-sm:hidden">
                                            {link === null ? (
                                                source.count
                                            ) : (
                                                <TransactionsCount count={source.count} link={link} />
                                            )}
                                        </td>
                                        <td className="text-right font-semibold whitespace-nowrap tabular-nums">
                                            {ron(source.ronMinor)}
                                        </td>
                                    </tr>
                                );
                            })}
                        </tbody>
                        <tfoot>
                            <tr>
                                <td>{words.total}</td>
                                <td className="max-sm:hidden" />
                                <td className="text-right tabular-nums max-sm:hidden">{count}</td>
                                <td className="text-right whitespace-nowrap tabular-nums">
                                    {ron(rows.reduce((sum, source) => sum + source.ronMinor, 0))}
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            )}
        </Panel>
    );
}
