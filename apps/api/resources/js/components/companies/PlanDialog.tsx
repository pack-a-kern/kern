import { Banknote, CalendarDays, Check, Gauge, KeyRound, Tag, X, type LucideIcon } from 'lucide-react';
import { useState, type JSX } from 'react';

import { savePlan } from '../../api/companiesApi';
import { useFormErrors } from '../../hooks/useFormErrors';
import { useTranslation } from '../../i18n';
import type { Dictionary } from '../../i18n/dictionary';
import { describeApiFailure } from '../../lib/apiErrors';
import type { AccessPlan } from '../../types/companiesAccess';
import ErrorText from '../ErrorText';
import { Field, FieldGrid, PanelButton, PanelDialog, PanelInput } from '../panel';

/**
 * A value read from the form: empty is null (no limit, no price), a well-formed one its number, anything else
 * `undefined` — said so at the field, never sent as null, which the server would take for "unlimited" or "free".
 */
type Parsed = number | null | undefined;

/** A limit as typed: a whole number, or empty for none. */
function limitOf(text: string): Parsed {
    const trimmed = text.trim();

    return trimmed === '' ? null : /^[0-9]+$/.test(trimmed) ? Number(trimmed) : undefined;
}

/** A price typed in lei — `49`, `49.90` or `49,90` — kept in bani; empty is free. */
function baniOf(text: string): Parsed {
    const trimmed = text.trim();

    if (trimmed === '') {
        return null;
    }

    const match = /^([0-9]+)(?:[.,]([0-9]{1,2}))?$/.exec(trimmed);

    return match === null ? undefined : Number(match[1]) * 100 + Number((match[2] ?? '').padEnd(2, '0'));
}

type LimitField = 'requestsPerMinute' | 'requestsPerDay' | 'keysPerAccount';

/** The plan's limits, each a whole number or empty for none — one field each, in this order. */
const LIMIT_FIELDS: { key: LimitField; icon: LucideIcon; label: (d: Dictionary) => string }[] = [
    { key: 'requestsPerMinute', icon: Gauge, label: (d) => d.pages.companiesAccess.perMinute },
    { key: 'requestsPerDay', icon: CalendarDays, label: (d) => d.pages.companiesAccess.perDay },
    { key: 'keysPerAccount', icon: KeyRound, label: (d) => d.pages.companiesAccess.keysPerAccount },
];

function textOf(value: number | null): string {
    return value === null ? '' : String(value);
}

/**
 * A plan made or edited: its name and its limits — requests a minute and a day, keys an account may hold, empty
 * for no limit — and a
 * monthly price that is only shown. Saved as typed; the server checks every value and says which is wrong.
 */
export default function PlanDialog(props: {
    /** Mounted only while open, so each opening starts from the props. */
    onClose: () => void;
    /** The plan to edit, or null for a new one. */
    plan: AccessPlan | null;
    onSaved: () => void;
}): JSX.Element {
    const { t } = useTranslation();
    const errors = useFormErrors();
    const [name, setName] = useState(props.plan?.name ?? '');
    const [limits, setLimits] = useState<Record<LimitField, string>>({
        requestsPerMinute: textOf(props.plan?.requestsPerMinute ?? null),
        requestsPerDay: textOf(props.plan?.requestsPerDay ?? null),
        keysPerAccount: textOf(props.plan?.keysPerAccount ?? null),
    });
    const [price, setPrice] = useState(
        props.plan === null || props.plan.monthlyPriceBani === null ? '' : String(props.plan.monthlyPriceBani / 100),
    );
    const [saving, setSaving] = useState(false);
    const [problem, setProblem] = useState<string | null>(null);

    const submit = async (): Promise<void> => {
        const monthlyPriceBani = baniOf(price);
        const parsed = {
            requestsPerMinute: limitOf(limits.requestsPerMinute),
            requestsPerDay: limitOf(limits.requestsPerDay),
            keysPerAccount: limitOf(limits.keysPerAccount),
        };
        let valid = true;

        if (monthlyPriceBani === undefined) {
            errors.set(
                'monthlyPriceBani',
                t((d) => d.pages.companiesAccess.notAPrice),
            );
            valid = false;
        }
        for (const field of LIMIT_FIELDS) {
            if (parsed[field.key] === undefined) {
                errors.set(
                    field.key,
                    t((d) => d.pages.companiesAccess.notWholeNumber),
                );
                valid = false;
            }
        }
        if (!valid || monthlyPriceBani === undefined) {
            return;
        }

        setSaving(true);
        setProblem(null);

        try {
            await savePlan(
                {
                    name,
                    monthlyPriceBani,
                    requestsPerMinute: parsed.requestsPerMinute ?? null,
                    requestsPerDay: parsed.requestsPerDay ?? null,
                    keysPerAccount: parsed.keysPerAccount ?? null,
                },
                props.plan?.id,
            );
            props.onSaved();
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
            title={t((d) => (props.plan === null ? d.pages.companiesAccess.planNew : d.pages.companiesAccess.planEdit))}
            description={t((d) => d.pages.companiesAccess.planHint)}
            actions={
                <>
                    <PanelButton onClick={props.onClose}>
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
                        <Check className="size-3.5" aria-hidden="true" />
                        {t((d) => d.pages.companiesAccess.save)}
                    </PanelButton>
                </>
            }
        >
            <div className="space-y-3">
                <ErrorText message={problem} />
                <Field label={t((d) => d.pages.companiesAccess.planName)} error={errors.get('name')}>
                    <PanelInput
                        icon={<Tag className="size-3.5" />}
                        value={name}
                        autoComplete="off"
                        onChange={(event) => {
                            setName(event.target.value);
                            errors.clear('name');
                        }}
                    />
                </Field>
                <FieldGrid>
                    {LIMIT_FIELDS.map((field) => (
                        <Field
                            key={field.key}
                            label={t(field.label)}
                            hint={t((d) => d.pages.companiesAccess.emptyIsUnlimited)}
                            error={errors.get(field.key)}
                        >
                            <PanelInput
                                icon={<field.icon className="size-3.5" />}
                                type="number"
                                inputMode="numeric"
                                min={1}
                                value={limits[field.key]}
                                onChange={(event) => {
                                    const value = event.target.value;
                                    setLimits((current) => ({ ...current, [field.key]: value }));
                                    errors.clear(field.key);
                                }}
                            />
                        </Field>
                    ))}
                    <Field
                        label={t((d) => d.pages.companiesAccess.price)}
                        unit="RON"
                        hint={t((d) => d.pages.companiesAccess.priceHint)}
                        error={errors.get('monthlyPriceBani')}
                    >
                        <PanelInput
                            icon={<Banknote className="size-3.5" />}
                            inputMode="decimal"
                            value={price}
                            onChange={(event) => {
                                setPrice(event.target.value);
                                errors.clear('monthlyPriceBani');
                            }}
                        />
                    </Field>
                </FieldGrid>
            </div>
        </PanelDialog>
    );
}
