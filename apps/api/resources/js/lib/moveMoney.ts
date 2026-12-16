import type { TransactionSummary } from '../types/wallet';

/**
 * Whether a row's money can be moved on to another account: money that came into an investments account
 * — a dividend, a coupon, a sale's proceeds — not itself half of a move, and not moved on already.
 */
export function isMovable(transaction: TransactionSummary): boolean {
    return (
        transaction.accountKind === 'INVESTMENTS' &&
        transaction.amountMinor > 0 &&
        transaction.movedWithAccountId === null &&
        transaction.movedBy === null
    );
}

/** What ticked rows move as one: their account, their currency, what they come to, and the rows. */
export interface MoveSource {
    accountId: string;
    currencyCode: string;
    totalMinor: number;
    /** The rows themselves, marked as moved once the move is made. */
    transactionIds: string[];
}

/**
 * The move several ticked rows make together, or null when they cannot: every one movable, all of one
 * investments account — which keeps one currency — so the money leaves one place as one sum.
 */
export function moveSourceOf(transactions: readonly TransactionSummary[]): MoveSource | null {
    const [first] = transactions;

    if (first === undefined || !transactions.every(isMovable)) {
        return null;
    }

    if (transactions.some((transaction) => transaction.accountId !== first.accountId)) {
        return null;
    }

    return {
        accountId: first.accountId,
        currencyCode: first.currencyCode,
        totalMinor: transactions.reduce((sum, transaction) => sum + transaction.amountMinor, 0),
        transactionIds: transactions.map((transaction) => transaction.id),
    };
}
