import { Link } from '@inertiajs/react';
import { API_ACCESS } from '../../../lib/apiAccessLinks';
import { ArrowLeft, BookOpen, Braces, Play, Route as RouteIcon, SearchIcon, SquareTerminal } from 'lucide-react';
import { useEffect, useRef, useState, type JSX } from 'react';

import { getKeyApiReference } from '../../../api/companiesApi';
import ApiConsole from '../../../components/companies/ApiConsole';
import { endpointKey, METHOD_TONE } from '../../../lib/apiEndpoints';
import { EmptyState, Page, Panel, PanelButton, Pill, TableSkeleton } from '../../../components/panel';
import { useTranslation } from '../../../i18n';
import { describeApiFailure } from '../../../lib/apiErrors';
import { cn } from '../../../lib/utils';
import type { KeyApiEndpoint, KeyApiReference } from '../../../types/companiesAccess';

/** A docblock's prose, its `backticked` names set as code. */
function Prose({ text }: { text: string }): JSX.Element {
    return (
        <p className="note whitespace-pre-line">
            {text.split(/`([^`]+)`/).map((part, index) =>
                index % 2 === 1 ? (
                    <code key={index} className="mono-strong">
                        {part}
                    </code>
                ) : (
                    part
                ),
            )}
        </p>
    );
}

/**
 * The API read with a key, as the server describes it from its own routes and docblocks — nothing on this page is
 * written by hand, so it says what the code does today. A console first, to try any endpoint with a key and see its
 * real answer; then each endpoint: its method and address, what it answers, its path and query parameters.
 */
export default function CompaniesReference(): JSX.Element {
    const { t } = useTranslation();
    const words = t((d) => d.pages.companiesReference);
    const [reference, setReference] = useState<KeyApiReference | null>(null);
    const [failure, setFailure] = useState<string | null>(null);
    const [selected, setSelected] = useState('');
    const consoleRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        let active = true;

        getKeyApiReference().then(
            (loaded) => {
                if (active) {
                    setReference(loaded);
                }
            },
            (cause: unknown) => {
                if (active) {
                    setFailure(describeApiFailure(cause, t));
                }
            },
        );

        return () => {
            active = false;
        };
    }, [t]);

    const endpoints = reference?.groups.flatMap((group) => group.endpoints) ?? [];
    const tryIt = (endpoint: KeyApiEndpoint): void => {
        setSelected(endpointKey(endpoint));
        consoleRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };

    return (
        <Page title={words.title} lede={words.description}>
            <div ref={consoleRef}>
                <Panel
                    icon={
                        <Link href={API_ACCESS} className="grid size-full place-items-center" aria-label={words.back}>
                            <ArrowLeft className="size-4" aria-hidden="true" />
                        </Link>
                    }
                    title={words.consoleTitle}
                    description={words.authHint}
                >
                    {reference === null ? (
                        failure === null ? (
                            <TableSkeleton />
                        ) : (
                            <EmptyState icon={<BookOpen className="size-5" />} title={failure} />
                        )
                    ) : (
                        <ApiConsole
                            origin={reference.origin}
                            endpoints={endpoints}
                            selected={selected}
                            onSelect={setSelected}
                        />
                    )}
                </Panel>
            </div>

            {reference?.groups.map((group) => (
                <Panel key={group.title} icon={<RouteIcon className="size-4" />} title={group.title} flush>
                    {group.description === '' ? null : (
                        <div className="border-border border-b px-4 py-3">
                            <Prose text={group.description} />
                        </div>
                    )}
                    <div className="divide-border divide-y">
                        {group.endpoints.map((endpoint) => (
                            <section key={endpointKey(endpoint)} className="space-y-2 px-4 py-3">
                                <div className="flex flex-wrap items-center justify-between gap-2">
                                    <div className="flex min-w-0 flex-wrap items-center gap-2">
                                        <Pill className={cn('tone', METHOD_TONE[endpoint.method] ?? 'tone-plain')}>
                                            {endpoint.method}
                                        </Pill>
                                        <code className="mono-strong break-all">{endpoint.path}</code>
                                    </div>
                                    <PanelButton
                                        aria-label={`${words.tryIt} ${endpointKey(endpoint)}`}
                                        onClick={() => {
                                            tryIt(endpoint);
                                        }}
                                    >
                                        <Play className="size-3.5" aria-hidden="true" />
                                        <span className="hidden sm:inline">{words.tryIt}</span>
                                    </PanelButton>
                                </div>
                                {endpoint.description === '' ? null : <Prose text={endpoint.description} />}
                                {endpoint.pathParameters.length === 0 &&
                                endpoint.queryParameters.length === 0 ? null : (
                                    <div className="flex flex-wrap items-center gap-1.5">
                                        {endpoint.pathParameters.map((parameter) => (
                                            <Pill key={parameter.name} tone="accent">
                                                <Braces aria-hidden="true" />
                                                {parameter.pattern === null
                                                    ? parameter.name
                                                    : `${parameter.name}: ${parameter.pattern.split('|').join(' | ')}`}
                                            </Pill>
                                        ))}
                                        {endpoint.queryParameters.map((name) => (
                                            <Pill key={name}>
                                                <SearchIcon aria-hidden="true" />
                                                {name}
                                            </Pill>
                                        ))}
                                    </div>
                                )}
                            </section>
                        ))}
                    </div>
                </Panel>
            ))}

            {reference === null ? null : (
                <p className="note flex items-center gap-1.5">
                    <SquareTerminal className="size-3.5" aria-hidden="true" />
                    {words.generated.replace('{count}', String(endpoints.length))}
                </p>
            )}
        </Page>
    );
}
