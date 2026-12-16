import { Landmark } from 'lucide-react';
import { useState, type JSX } from 'react';
import { toast } from 'sonner';

import { moveMoney } from '../../api/walletApi';
import { Field, FieldGrid, PanelButton, PanelDialog, PanelInput, PanelSelect } from '../panel';
import { PanelDate } from '../PanelDatePicker';
import { useAccountNames } from '../../hooks/useAccountNames';
import { useFormErrors } from '../../hooks/useFormErrors';
import { useTranslation } from '../../i18n';
import { reportApiFailure } from '../../lib/apiErrors';
import { toISODate } from '../../lib/format';
import type { MoveSource } from '../../lib/moveMoney';
import { MINOR_PER_MAJOR, isStreamKind, typedMinor, type AccountSummary } from '../../types/wallet';

/**
 * Money taken out of an investments account into one of the taxpayer's own — the dividends of the ticked
 * rows, withdrawn from the broker to the bank.
 *
 * The amount starts as what the ticked rows come to and can be changed: a withdrawal is often a round sum,
 * or several payouts at once. The accounts offered are those that take this currency. The server refuses
 * more than the account holds from that day on; the reason is said here and the dialog stays open.
 */
export default function MoveMoneyDialog(props: {
    subjectId: string;
    source: MoveSource;
    /** How many rows were ticked — named under the amount when more than one. */
    count: number;
    accounts: readonly AccountSummary[];
    onClose: () => void;
    onMoved: () => void;
}): JSX.Element {
    const { t } = useTranslation();
    const words = t((d) => d.pages.walletTransactions.move);
    const accountNames = useAccountNames();
    const errors = useFormErrors();

    const from = props.accounts.find((account) => account.id === props.source.accountId);
    // Into an account that takes transactions and this currency — one of no currency of its own takes any.
    const destinations = props.accounts.filter(
        (account) =>
            isStreamKind(account.kind) &&
            (account.currencyCode === null || account.currencyCode === props.source.currencyCode),
    );
    const [to, setTo] = useState(
        () => (destinations.find((account) => account.kind === 'GENERAL') ?? destinations[0])?.id ?? '',
    );
    const [amount, setAmount] = useState(String(props.source.totalMinor / MINOR_PER_MAJOR));
    const [bookedAt, setBookedAt] = useState(() => toISODate(new Date()));
    const [working, setWorking] = useState(false);
    const amountMinor = typedMinor(amount);
    const ready = to !== '' && amountMinor !== null && amountMinor > 0 && bookedAt !== '';

    const submit = async (): Promise<void> => {
        if (!ready) {
            return;
        }

        setWorking(true);
        errors.reset();

        try {
            await moveMoney(props.subjectId, {
                fromAccountId: props.source.accountId,
                toAccountId: to,
                amountMinor,
                bookedAt,
                transactionIds: props.source.transactionIds,
            });
            toast.success(words.moved);
            props.onMoved();
        } catch (cause) {
            // A field the server named is shown under it; anything else — the balance — as a toast.
            if (!errors.capture(cause)) {
                reportApiFailure(cause, t);
            }
        } finally {
            setWorking(false);
        }
    };

    return (
        <PanelDialog
            open
            onOpenChange={(next) => {
                if (!next && !working) {
                    props.onClose();
                }
            }}
            title={words.title}
            description={words.hint.replace('{account}', from === undefined ? '' : accountNames.name(from))}
            actions={
                <>
                    <PanelButton variant="outline" onClick={props.onClose} disabled={working}>
                        {t((d) => d.common.cancel)}
                    </PanelButton>
                    <PanelButton primary onClick={() => void submit()} disabled={working || !ready}>
                        {working ? words.moving : words.submit}
                    </PanelButton>
                </>
            }
        >
            <FieldGrid>
                <Field
                    label={words.to}
                    error={errors.get('to_account_id')}
                    hint={
                        destinations.length === 0
                            ? words.noDestination.replace('{currency}', props.source.currencyCode)
                            : undefined
                    }
                >
                    <PanelSelect
                        icon={<Landmark className="size-3.5" aria-hidden="true" />}
                        value={to}
                        onValueChange={setTo}
                        options={destinations.map((account) => ({
                            value: account.id,
                            label: accountNames.option(account),
                        }))}
                    />
                </Field>
                <Field
                    label={words.amount}
                    htmlFor="move-amount"
                    error={errors.get('amount_minor')}
                    hint={props.count > 1 ? words.amountTicked.replace('{count}', String(props.count)) : undefined}
                >
                    <PanelInput
                        id="move-amount"
                        icon={null}
                        inputMode="decimal"
                        autoComplete="off"
                        addonEnd={props.source.currencyCode}
                        value={amount}
                        aria-invalid={amountMinor === null ? true : undefined}
                        onChange={(event) => {
                            setAmount(event.target.value);
                        }}
                    />
                </Field>
                <Field label={words.date} htmlFor="move-date" error={errors.get('booked_at')}>
                    <PanelDate
                        block
                        disableFuture
                        value={bookedAt === '' ? null : bookedAt}
                        onChange={(next) => {
                            setBookedAt(next ?? '');
                        }}
                    />
                </Field>
            </FieldGrid>
        </PanelDialog>
    );
}
