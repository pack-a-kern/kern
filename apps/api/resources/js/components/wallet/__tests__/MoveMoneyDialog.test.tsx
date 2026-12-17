import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { toISODate } from '../../../lib/format';
import type { AccountSummary } from '../../../types/wallet';
import MoveMoneyDialog from '../MoveMoneyDialog';

const moveMoney = vi.fn<(subjectId: string, move: unknown) => Promise<void>>();

vi.mock('../../../api/walletApi', () => ({
    moveMoney: (subjectId: string, move: unknown) => moveMoney(subjectId, move),
}));

function account(overrides: Partial<AccountSummary>): AccountSummary {
    return {
        id: 'general',
        displayName: '',
        kind: 'GENERAL',
        heldAt: null,
        currencyCode: null,
        balances: [],
        source: 'MANUAL',
        deposit: null,
        ...overrides,
    };
}

const accounts = [
    account({ id: 'broker-ron', kind: 'INVESTMENTS', heldAt: 'BROKER', currencyCode: 'RON' }),
    account({ id: 'general' }),
    account({ id: 'eur-only', kind: 'OTHER', displayName: 'Cont EUR', currencyCode: 'EUR' }),
];

function open(onMoved = vi.fn()) {
    render(
        <MoveMoneyDialog
            subjectId="subject-1"
            source={{
                accountId: 'broker-ron',
                currencyCode: 'RON',
                totalMinor: 10_000,
                transactionIds: ['tx-a', 'tx-b'],
            }}
            count={2}
            accounts={accounts}
            onClose={vi.fn()}
            onMoved={onMoved}
        />,
    );

    return onMoved;
}

describe('moving money out of an investments account', () => {
    beforeEach(() => {
        moveMoney.mockReset();
        moveMoney.mockResolvedValue();
    });

    afterEach(() => {
        cleanup();
    });

    it('starts with what the ticked rows come to, into General, and sends it as typed', async () => {
        const user = userEvent.setup();
        const onMoved = open();

        const amount = screen.getByRole('textbox', { name: 'Amount' });
        expect(amount).toHaveProperty('value', '100');
        expect(screen.getByText('The 2 ticked transactions come to this.')).toBeTruthy();

        await user.clear(amount);
        await user.type(amount, '84,50');
        await user.click(screen.getByRole('button', { name: 'Move' }));

        expect(moveMoney).toHaveBeenCalledWith('subject-1', {
            fromAccountId: 'broker-ron',
            toAccountId: 'general',
            amountMinor: 8_450,
            // The local day, as the dialog takes it: UTC's is still yesterday for an hour or two after midnight.
            bookedAt: toISODate(new Date()),
            // The ticked payouts go with the move, to be shown as moved.
            transactionIds: ['tx-a', 'tx-b'],
        });
        expect(onMoved).toHaveBeenCalled();
    });

    it('offers no account of another currency, and moves nothing that cannot be read', async () => {
        const user = userEvent.setup();
        open();

        expect(screen.queryByText('Cont EUR')).toBeNull();

        const amount = screen.getByRole('textbox', { name: 'Amount' });
        await user.clear(amount);
        await user.type(amount, 'o sută');

        expect(screen.getByRole('button', { name: 'Move' })).toHaveProperty('disabled', true);
    });
});
