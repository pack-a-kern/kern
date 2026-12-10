import { Shapes } from 'lucide-react';
import { useMemo, useState, type JSX } from 'react';
import { toast } from 'sonner';

import { classifyTransaction, updateTransaction } from '../../api/walletApi';
import { Field, FieldGrid, PanelButton, PanelDialog, PanelSelect } from '../panel';
import CounterpartyInput from './CounterpartyInput';
import TagsInput from './TagsInput';
import { useTranslation } from '../../i18n';
import { describeApiFailure } from '../../lib/apiErrors';
import { applyInTurn } from '../../lib/applyInTurn';
import { categoriesFor, type Tag, type TaxCategory, type TransactionSummary } from '../../types/wallet';

/** Which bulk change the dialog makes. */
export type BulkChange = 'payee' | 'category' | 'tags';

/**
 * The payee, or the tax category, of every ticked transaction at once.
 *
 * Each row is changed through the endpoint that changes one — the same checks, the same refusals (a
 * locked year, a generated row), the same entry in the history — one after the other, stopping at
 * the first the server refuses ({@link applyInTurn}).
 *
 * A category is one split for the whole amount, as the edit form gives it: a row split across several
 * categories gets this one for all of it, and "Classify later" returns every row to the worklist. The
 * categories offered are those that fit every ticked row — money in and money out have different
 * ones, so a selection of both is offered only the categories that fit either.
 *
 * Tags are added and removed rather than replaced: "add 'travel' to these" must not take off the other
 * tags each of them already has, which a single set for all of them would. The server applies the change
 * to each row as it then is — a set computed here, from rows fetched on earlier pages, could put back a
 * tag removed since.
 */
export default function BulkTransactionDialog(props: {
    change: BulkChange;
    subjectId: string;
    transactions: readonly TransactionSummary[];
    categories: readonly TaxCategory[];
    countries: readonly { code: string; name: string }[];
    /** The taxpayer's tags, offered while typing one to add. */
    tags?: readonly Tag[];
    onClose: () => void;
    /** Told how many rows were changed, once the dialog has finished — every one, or up to a refusal. */
    onApplied: (done: number) => void;
}): JSX.Element {
    const { t } = useTranslation();
    const [counterparty, setCounterparty] = useState('');
    const [category, setCategory] = useState('');
    const [country, setCountry] = useState('RO');
    const [adding, setAdding] = useState<string[]>([]);
    const [removing, setRemoving] = useState<string[]>([]);
    const [working, setWorking] = useState(false);
    const count = props.transactions.length;

    /** What can be taken off: the tags the ticked rows carry between them, not every tag there is. */
    const carried = useMemo(() => {
        const byName = new Map<string, Tag>();

        for (const transaction of props.transactions) {
            for (const tag of transaction.tags) {
                byName.set(tag.name, tag);
            }
        }

        return [...byName.values()];
    }, [props.transactions]);

    const offered = useMemo(() => {
        const directions = new Set(
            props.transactions.map((transaction) => (transaction.amountMinor < 0 ? 'out' : 'in')),
        );
        const [only] = directions;

        return directions.size === 1 && only !== undefined
            ? categoriesFor([...props.categories], only)
            : props.categories.filter((candidate) => candidate.direction === 'either');
    }, [props.transactions, props.categories]);

    const apply = async (): Promise<void> => {
        setWorking(true);

        const { done, failure } = await applyInTurn(props.transactions, async (transaction) => {
            if (props.change === 'tags') {
                // The change, not a set worked out here: the server applies it to the tags the row has
                // when it writes, and leaves a row it would not change as it is.
                await updateTransaction(props.subjectId, transaction.id, { tags_add: adding, tags_remove: removing });

                return;
            }

            if (props.change === 'payee') {
                await updateTransaction(props.subjectId, transaction.id, {
                    counterparty: counterparty.trim() === '' ? null : counterparty.trim(),
                });

                return;
            }

            await classifyTransaction(
                props.subjectId,
                transaction.id,
                category === ''
                    ? []
                    : [
                          {
                              amount_minor: transaction.amountMinor,
                              category_code: category,
                              country_code: country === 'RO' ? null : country,
                          },
                      ],
            );
        });

        setWorking(false);

        if (failure === undefined) {
            toast.success(t((d) => d.pages.walletTransactions.bulk.done).replace('{count}', String(done)));
        } else {
            toast.error(
                t((d) => d.pages.walletTransactions.bulk.stopped)
                    .replace('{done}', String(done))
                    .replace('{count}', String(count)),
                { description: describeApiFailure(failure, t) },
            );
        }

        props.onApplied(done);
    };

    const title =
        props.change === 'payee'
            ? t((d) => d.pages.walletTransactions.bulk.payeeTitle)
            : props.change === 'tags'
              ? t((d) => d.pages.walletTransactions.bulk.tagsTitle)
              : t((d) => d.pages.walletTransactions.bulk.categoryTitle);
    const hint =
        props.change === 'payee'
            ? t((d) => d.pages.walletTransactions.bulk.payeeHint)
            : props.change === 'tags'
              ? t((d) => d.pages.walletTransactions.bulk.tagsHint)
              : t((d) => d.pages.walletTransactions.bulk.categoryHint);
    // A tag change that adds nothing and removes nothing would only send the rows back as they are.
    const nothingToDo = props.change === 'tags' && adding.length === 0 && removing.length === 0;

    return (
        <PanelDialog
            open
            onOpenChange={(next) => {
                if (!next && !working) {
                    props.onClose();
                }
            }}
            title={title}
            description={hint.replace('{count}', String(count))}
            actions={
                <>
                    <PanelButton variant="outline" onClick={props.onClose} disabled={working}>
                        {t((d) => d.common.cancel)}
                    </PanelButton>
                    <PanelButton primary onClick={() => void apply()} disabled={working || nothingToDo}>
                        {working
                            ? t((d) => d.pages.walletTransactions.bulk.applying)
                            : t((d) => d.pages.walletTransactions.bulk.apply).replace('{count}', String(count))}
                    </PanelButton>
                </>
            }
        >
            <FieldGrid>
                {props.change === 'tags' ? (
                    <>
                        <Field label={t((d) => d.pages.walletTransactions.bulk.tagsAdd)} htmlFor="bulk-tags-add">
                            <TagsInput
                                id="bulk-tags-add"
                                value={adding}
                                suggestions={[...(props.tags ?? [])]}
                                onChange={(next) => {
                                    setAdding(next);
                                    // One name cannot be both put on and taken off.
                                    setRemoving((current) => current.filter((name) => !next.includes(name)));
                                }}
                            />
                        </Field>
                        <Field label={t((d) => d.pages.walletTransactions.bulk.tagsRemove)} htmlFor="bulk-tags-remove">
                            <TagsInput
                                id="bulk-tags-remove"
                                value={removing}
                                suggestions={carried}
                                onChange={(next) => {
                                    setRemoving(next);
                                    setAdding((current) => current.filter((name) => !next.includes(name)));
                                }}
                            />
                        </Field>
                    </>
                ) : props.change === 'payee' ? (
                    <Field
                        label={t((d) => d.pages.walletTransactions.form.counterparty)}
                        htmlFor="bulk-counterparty"
                        hint={t((d) => d.pages.walletTransactions.bulk.payeeEmpty)}
                    >
                        <CounterpartyInput
                            id="bulk-counterparty"
                            subjectId={props.subjectId}
                            value={counterparty}
                            onChange={setCounterparty}
                        />
                    </Field>
                ) : (
                    <>
                        <Field label={t((d) => d.pages.walletTransactions.classify.category)}>
                            <PanelSelect
                                icon={<Shapes className="size-3.5" aria-hidden="true" />}
                                searchable
                                value={category}
                                placeholder={t((d) => d.pages.walletTransactions.classify.later)}
                                emptyLabel={t((d) => d.pages.walletTransactions.classify.later)}
                                onValueChange={setCategory}
                                options={offered.map((candidate) => ({
                                    value: candidate.code,
                                    label: t(
                                        (d) => d.pages.walletTransactions.categories[candidate.code] ?? candidate.code,
                                    ),
                                }))}
                            />
                        </Field>
                        {/* Only once a category is chosen: the country qualifies the answer, as on the form. */}
                        {category === '' ? null : (
                            <Field label={t((d) => d.pages.walletTransactions.classify.country)}>
                                <PanelSelect
                                    searchable
                                    value={country}
                                    onValueChange={setCountry}
                                    options={props.countries.map((candidate) => ({
                                        value: candidate.code,
                                        label: candidate.name,
                                    }))}
                                />
                            </Field>
                        )}
                    </>
                )}
            </FieldGrid>
        </PanelDialog>
    );
}
