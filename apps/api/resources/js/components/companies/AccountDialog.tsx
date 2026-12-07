import { Bot, Check, Tags, X } from 'lucide-react';
import { useState, type JSX } from 'react';

import { saveAccount } from '../../api/companiesApi';
import { useFormErrors } from '../../hooks/useFormErrors';
import { useTranslation } from '../../i18n';
import { describeApiFailure } from '../../lib/apiErrors';
import type { AccessAccount, AccessPlan } from '../../types/companiesAccess';
import ErrorText from '../ErrorText';
import { Field, PanelButton, PanelDialog, PanelInput, PanelSelect } from '../panel';

/**
 * A service account made or edited: a name an administrator will recognise — the site or program that reads the
 * API — and the plan it is held to. A new one starts on the default plan.
 */
export default function AccountDialog(props: {
    /** Mounted only while open, so each opening starts from the props. */
    onClose: () => void;
    /** The account to edit, or null for a new one. */
    account: AccessAccount | null;
    plans: AccessPlan[];
    onSaved: (id: string) => void;
}): JSX.Element {
    const { t } = useTranslation();
    const errors = useFormErrors();
    const [name, setName] = useState(props.account?.name ?? '');
    const [planId, setPlanId] = useState(
        props.account?.plan.id ?? props.plans.find((plan) => plan.isDefault)?.id ?? '',
    );
    const [saving, setSaving] = useState(false);
    const [problem, setProblem] = useState<string | null>(null);

    const submit = async (): Promise<void> => {
        setSaving(true);
        setProblem(null);

        try {
            const id = await saveAccount({ name, planId }, props.account?.id);
            props.onSaved(id);
            props.onClose();
        } catch (cause: unknown) {
            if (!errors.capture(cause)) {
                setProblem(describeApiFailure(cause, t));
            }
        } finally {
            setSaving(false);
        }
    };

    return (
        <PanelDialog
            size="lg"
            open
            onOpenChange={(next) => {
                if (!next) {
                    props.onClose();
                }
            }}
            title={t((d) =>
                props.account === null ? d.pages.companiesAccess.accountNew : d.pages.companiesAccess.accountEdit,
            )}
            description={t((d) => d.pages.companiesAccess.accountHint)}
            actions={
                <>
                    <PanelButton onClick={props.onClose}>
                        <X className="size-3.5" aria-hidden="true" />
                        {t((d) => d.common.cancel)}
                    </PanelButton>
                    <PanelButton
                        primary
                        disabled={name.trim() === '' || planId === '' || saving}
                        onClick={() => {
                            void submit();
                        }}
                    >
                        <Check className="size-3.5" aria-hidden="true" />
                        {t((d) => d.pages.companiesAccess.save)}
                    </PanelButton>
                </>
            }
        >
            <div className="space-y-3">
                <ErrorText message={problem} />
                <Field label={t((d) => d.pages.companiesAccess.accountName)} error={errors.get('name')}>
                    <PanelInput
                        icon={<Bot className="size-3.5" />}
                        value={name}
                        autoComplete="off"
                        placeholder={t((d) => d.pages.companiesAccess.accountNamePlaceholder)}
                        onChange={(event) => {
                            setName(event.target.value);
                            errors.clear('name');
                        }}
                    />
                </Field>
                <Field label={t((d) => d.pages.companiesAccess.columns.plan)} error={errors.get('planId')}>
                    <PanelSelect
                        icon={<Tags className="size-3.5" aria-hidden="true" />}
                        value={planId}
                        onValueChange={(next) => {
                            setPlanId(next);
                            errors.clear('planId');
                        }}
                        options={props.plans.map((plan) => ({ value: plan.id, label: plan.name }))}
                    />
                </Field>
            </div>
        </PanelDialog>
    );
}
