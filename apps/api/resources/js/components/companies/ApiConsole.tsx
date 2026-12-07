import { Braces, KeyRound, Play, Route as RouteIcon, SearchIcon, Timer } from 'lucide-react';
import { useState, type JSX } from 'react';

import { useTranslation } from '../../i18n';
import { cn } from '../../lib/utils';
import type { KeyApiEndpoint } from '../../types/companiesAccess';
import { CopyField, EmptyState, Field, FieldGrid, PanelButton, PanelInput, PanelSelect, Pill } from '../panel';

/** A method's colour: a read in teal, a change in orange — always beside its name. */
export const METHOD_TONE: Record<string, string> = { GET: 'tone-teal', POST: 'tone-orange' };

/** An endpoint's own name in a list: its method and address. */
export function endpointKey(endpoint: KeyApiEndpoint): string {
    return `${endpoint.method} ${endpoint.path}`;
}

interface Answer {
    status: number;
    milliseconds: number;
    retryAfter: string | null;
    body: string;
}

/** The longest answer shown whole; past it the rest is cut, said so, and left to the command to fetch. */
const SHOWN_CHARACTERS = 200_000;

/**
 * The key API tried from the page: a key, an endpoint, its parameters — and then the request as a command to copy,
 * and its real answer, status, time and all. The key is kept in this component's memory only: never stored, never
 * sent anywhere but the API itself, gone with the page. The request is the browser's own, without the session's
 * cookie, to the same keyed address a program uses — so it is authenticated, limited and counted as theirs is.
 */
export default function ApiConsole(props: {
    origin: string;
    endpoints: KeyApiEndpoint[];
    /** The endpoint chosen, and the way to choose another — held by the page, so its list can choose too. */
    selected: string;
    onSelect: (key: string) => void;
}): JSX.Element {
    const { t } = useTranslation();
    const words = t((d) => d.pages.companiesReference);
    const endpoint =
        props.endpoints.find((candidate) => endpointKey(candidate) === props.selected) ?? props.endpoints[0];
    const [key, setKey] = useState('');
    const [values, setValues] = useState<Record<string, string>>({});
    const [answer, setAnswer] = useState<Answer | null>(null);
    const [failure, setFailure] = useState<string | null>(null);
    const [sending, setSending] = useState(false);

    if (endpoint === undefined) {
        return <EmptyState icon={<RouteIcon className="size-5" />} title={words.none} />;
    }

    const valueOf = (name: string): string => values[`${endpointKey(endpoint)}:${name}`] ?? '';
    const setValue = (name: string, value: string): void => {
        setValues((current) => ({ ...current, [`${endpointKey(endpoint)}:${name}`]: value }));
    };

    // A path parameter must be there and match its route's pattern; otherwise the route would answer 404.
    const invalid = endpoint.pathParameters.filter((parameter) => {
        const value = valueOf(parameter.name).trim();

        return value === '' || (parameter.pattern !== null && !new RegExp(`^(?:${parameter.pattern})$`).test(value));
    });
    const path = endpoint.pathParameters.reduce(
        (built, parameter) =>
            built.replace(
                `{${parameter.name}}`,
                encodeURIComponent(valueOf(parameter.name).trim() || `{${parameter.name}}`),
            ),
        endpoint.path,
    );
    const query = new URLSearchParams(
        endpoint.queryParameters
            .map((name): [string, string] => [name, valueOf(name).trim()])
            .filter(([, value]) => value !== ''),
    ).toString();
    const address = query === '' ? path : `${path}?${query}`;
    const flag = endpoint.method === 'GET' ? '' : `-X ${endpoint.method} `;
    const command = `curl ${flag}-H "Authorization: Bearer $TAXOS_API_KEY" "${props.origin}${address}"`;

    const send = async (): Promise<void> => {
        setSending(true);
        setFailure(null);
        const started = performance.now();

        try {
            const response = await fetch(address, {
                method: endpoint.method,
                headers: { Accept: 'application/json', Authorization: `Bearer ${key.trim()}` },
                credentials: 'omit',
                cache: 'no-store',
            });
            const text = await response.text();
            let body = text;

            try {
                body = JSON.stringify(JSON.parse(text), null, 2);
            } catch {
                // Not JSON: shown as it came.
            }

            setAnswer({
                status: response.status,
                milliseconds: Math.round(performance.now() - started),
                retryAfter: response.headers.get('Retry-After'),
                body,
            });
        } catch {
            setAnswer(null);
            setFailure(words.unreachable);
        } finally {
            setSending(false);
        }
    };

    return (
        <div className="space-y-4">
            <FieldGrid>
                <Field label={words.key} hint={words.keyHint}>
                    <PanelInput
                        icon={<KeyRound className="size-3.5" />}
                        type="password"
                        autoComplete="off"
                        spellCheck={false}
                        placeholder={words.keyPlaceholder}
                        value={key}
                        onChange={(event) => {
                            setKey(event.target.value);
                        }}
                    />
                </Field>
                <Field label={words.endpoint}>
                    <PanelSelect
                        icon={<RouteIcon className="size-3.5" aria-hidden="true" />}
                        value={endpointKey(endpoint)}
                        onValueChange={(next) => {
                            props.onSelect(next);
                            setAnswer(null);
                            setFailure(null);
                        }}
                        options={props.endpoints.map((candidate) => ({
                            value: endpointKey(candidate),
                            label: endpointKey(candidate),
                        }))}
                    />
                </Field>
                {endpoint.pathParameters.map((parameter) => {
                    const typed = valueOf(parameter.name).trim();
                    const wrong = typed !== '' && invalid.includes(parameter);

                    return (
                        <Field
                            key={`path:${parameter.name}`}
                            label={parameter.name}
                            hint={
                                parameter.pattern === null
                                    ? words.required
                                    : words.pattern.replace('{pattern}', parameter.pattern.split('|').join(' | '))
                            }
                            error={wrong ? words.notMatching : undefined}
                        >
                            <PanelInput
                                icon={<Braces className="size-3.5" />}
                                autoComplete="off"
                                spellCheck={false}
                                value={valueOf(parameter.name)}
                                onChange={(event) => {
                                    setValue(parameter.name, event.target.value);
                                }}
                            />
                        </Field>
                    );
                })}
                {endpoint.queryParameters.map((name) => (
                    <Field key={`query:${name}`} label={name} hint={words.optional}>
                        <PanelInput
                            icon={<SearchIcon className="size-3.5" />}
                            autoComplete="off"
                            spellCheck={false}
                            value={valueOf(name)}
                            onChange={(event) => {
                                setValue(name, event.target.value);
                            }}
                        />
                    </Field>
                ))}
            </FieldGrid>

            <Field label={words.command}>
                <CopyField
                    value={command}
                    icon={<RouteIcon className="size-3.5" />}
                    copyLabel={t((d) => d.common.copy)}
                    copiedLabel={t((d) => d.common.copied)}
                />
            </Field>

            <div className="flex flex-wrap items-center justify-between gap-2">
                <span className="note">{endpoint.description === '' ? null : endpoint.description.split('\n')[0]}</span>
                <PanelButton
                    primary
                    disabled={sending || key.trim() === '' || invalid.length > 0}
                    onClick={() => {
                        void send();
                    }}
                >
                    <Play className="size-3.5" aria-hidden="true" />
                    {sending ? words.sending : words.send}
                </PanelButton>
            </div>

            {failure === null ? null : <p className="text-destructive text-sm">{failure}</p>}

            {answer === null ? null : (
                <div className="space-y-2">
                    <div className="flex flex-wrap items-center gap-1.5">
                        <Pill
                            className={cn(
                                answer.status < 300 && 'bg-success/10 text-success',
                                answer.status >= 400 && answer.status < 500 && 'bg-warning/15 text-warning',
                                answer.status >= 500 && 'bg-destructive/10 text-destructive',
                            )}
                        >
                            {`HTTP ${String(answer.status)}`}
                        </Pill>
                        <Pill>
                            <Timer aria-hidden="true" />
                            {words.milliseconds.replace('{ms}', String(answer.milliseconds))}
                        </Pill>
                        {answer.retryAfter === null ? null : (
                            <Pill tone="locked">{words.retryAfter.replace('{seconds}', answer.retryAfter)}</Pill>
                        )}
                        <Pill className={cn('tone', METHOD_TONE[endpoint.method] ?? 'tone-plain')}>
                            {endpoint.method}
                        </Pill>
                    </div>
                    <pre className="api-console-answer" aria-label={words.response}>
                        {answer.body.length > SHOWN_CHARACTERS
                            ? `${answer.body.slice(0, SHOWN_CHARACTERS)}\n…\n${words.cut}`
                            : answer.body === ''
                              ? words.emptyBody
                              : answer.body}
                    </pre>
                </div>
            )}
        </div>
    );
}
