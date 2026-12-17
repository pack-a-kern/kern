import { Link } from '@inertiajs/react';
import { type JSX } from 'react';
import { useTranslation } from '../i18n';
import { transactionsHref, type TransactionLink } from '../lib/transactionLink';

/**
 * A count of transactions that opens the list narrowed to exactly those — the month, the account, the
 * category, the payee, whichever the figure was counted over.
 */
export function TransactionsCount(props: { count: number; link: TransactionLink }): JSX.Element {
    const { t } = useTranslation();

    return (
        <Link
            href={transactionsHref(props.link)}
            className="hover:text-info tabular-nums underline decoration-dotted underline-offset-4"
            title={t((d) => d.common.showTransactions)}
        >
            {props.count}
        </Link>
    );
}
