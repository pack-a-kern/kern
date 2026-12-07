import { Check, KeyRound, Tag, X } from 'lucide-react';
import { useState, type JSX } from 'react';
import { toast } from 'sonner';

import { issueApiKey } from '../../api/companiesApi';
import { useFormErrors } from '../../hooks/useFormErrors';
import { useTranslation } from '../../i18n';
import { describeApiFailure } from '../../lib/apiErrors';
import ErrorText from '../ErrorText';
import { CopyField, Field, PanelButton, PanelDialog, PanelInput } from '../panel';

/**
 * A new API key for an account.
 *
 * Two steps, because the key exists only once: the server makes it and returns it in the answer that creates it,
 * keeping only its hash — no screen can show it again. The second step shows it, copyable, with how a program
 * sends it, and says it will not be shown twice. Closing the dialog forgets it.
 */
export default function NewKeyDialog(props: {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    accountId: string;
    onIssued: () => void;
}): JSX.Element {
    const { t } = useTranslation();
    const errors = useFormErrors();
    const [name, setName] = useState('');
    const [saving, setSaving] = useState(false);
    const [secret, setSecret] = useState<string | null>(null);
    const [problem, setProblem] = useState<string | null>(null);

    const close = (): void => {
        setName('');
        setSecret(null);
        setProblem(null);
        errors.reset();
        props.onOpenChange(false);
    };

    const submit = async (): Promise<void> => {
        setSaving(true);
        setProblem(null);

        try {
            setSecret(await issueApiKey(props.accountId, name));
            props.onIssued();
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
            open={props.open}
            onOpenChange={(next) => {
                if (!next) {
                    close();
                }
            }}
            title={t((d) =>
                secret === null ? d.pages.companiesAccount.keyNew : d.pages.companiesAccount.keyDoneTitle,
            )}
            description={t((d) =>
                secret === null ? d.pages.companiesAccount.keyNewHint : d.pages.companiesAccount.keyDoneHint,
            )}
            actions={
                secret === null ? (
                    <>
                        <PanelButton onClick={close}>
                            <X className="size-3.5" aria-hidden="true" />
                            {t((d) => d.common.cancel)}
                        </PanelButton>
                        <PanelButton
                            primary
                            disabled={name.trim() === '' || saving}
                            onClick={() => {
                                void submit();
                            }}
                        >
                            <KeyRound className="size-3.5" aria-hidden="true" />
                            {t((d) => d.pages.companiesAccount.keyCreate)}
                        </PanelButton>
                    </>
                ) : (
                    <PanelButton primary onClick={close}>
                        <Check className="size-3.5" aria-hidden="true" />
                        {t((d) => d.pages.companiesAccount.keyDone)}
                    </PanelButton>
                )
            }
        >
            {secret === null ? (
                <div className="space-y-3">
                    <ErrorText message={problem} />
                    <Field label={t((d) => d.pages.companiesAccount.keyName)} error={errors.get('name')}>
                        <PanelInput
                            icon={<Tag className="size-3.5" />}
                            value={name}
                            autoComplete="off"
                            placeholder={t((d) => d.pages.companiesAccount.keyNamePlaceholder)}
                            onChange={(event) => {
                                setName(event.target.value);
                                errors.clear('name');
                            }}
                        />
                    </Field>
                </div>
            ) : (
                <div className="space-y-3">
                    <Field
                        label={t((d) => d.pages.companiesAccount.keyLabel)}
                        hint={t((d) => d.pages.companiesAccount.keyUsage)}
                    >
                        <CopyField
                            value={secret}
                            icon={<KeyRound className="size-3.5" />}
                            copyLabel={t((d) => d.common.copy)}
                            copiedLabel={t((d) => d.common.copied)}
                            onCopied={() => toast.success(t((d) => d.pages.companiesAccount.keyCopied))}
                        />
                    </Field>
                </div>
            )}
        </PanelDialog>
    );
}
