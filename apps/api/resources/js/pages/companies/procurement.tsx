import { Gavel, Layers } from 'lucide-react';
import { useEffect, useState, type JSX } from 'react';

import { listProcurement } from '../../api/companiesApi';
import ProcurementTable from '../../components/companies/ProcurementTable';
import {
    EmptyState,
    Page,
    Panel,
    PanelSelect,
    SearchInput,
    TableSkeleton,
    ToolbarRow,
    ToolbarRows,
} from '../../components/panel';
import { PanelDate } from '../../components/PanelDatePicker';
import Pagination from '../../components/Pagination';
import { useTranslation } from '../../i18n';
import { describeApiFailure } from '../../lib/apiErrors';
import { PROCUREMENT_KIND_LOOK, PROCUREMENT_KINDS } from '../../lib/procurementKinds';
import type { ProcurementPage } from '../../types/companyRegister';

/** The kinds of record SEAP publishes, as the list filters them (`ProcurementRecord`). */

/**
 * Public procurement from SEAP's open data: contracts awarded and direct acquisitions, newest first, filtered by
 * words in the title, by kind and by date. A title term too short to search by is refused by the server, which
 * says so in the card rather than returning most of the list.
 */
export default function CompaniesProcurement(): JSX.Element {
    const { t } = useTranslation();
    const [text, setText] = useState('');
    const [kind, setKind] = useState('');
    const [from, setFrom] = useState<string | null>(null);
    const [to, setTo] = useState<string | null>(null);
    const [page, setPage] = useState(1);
    const [found, setFound] = useState<ProcurementPage | null>(null);
    const [failure, setFailure] = useState<string | null>(null);

    // The words are sent once typing pauses, not with every key: each request reads a large table.
    const [term, setTerm] = useState('');
    useEffect(() => {
        const timer = window.setTimeout(() => {
            setTerm(text.trim());
            setPage(1);
        }, 400);

        return () => {
            window.clearTimeout(timer);
        };
    }, [text]);

    useEffect(() => {
        let active = true;

        listProcurement({ q: term, kind, from: from ?? '', to: to ?? '', page }).then(
            (loaded) => {
                if (active) {
                    setFound(loaded);
                    setFailure(null);
                }
            },
            (cause: unknown) => {
                if (active) {
                    setFound(null);
                    setFailure(describeApiFailure(cause, t));
                }
            },
        );

        return () => {
            active = false;
        };
    }, [term, kind, from, to, page, t]);

    return (
        <Page
            title={t((d) => d.pages.companiesProcurement.title)}
            lede={t((d) => d.pages.companiesProcurement.description)}
        >
            <Panel
                title={t((d) => d.pages.companiesProcurement.panelTitle)}
                icon={<Gavel className="size-4" />}
                flush
                foot={
                    found === null ? undefined : (
                        <Pagination
                            page={found.page}
                            pageSize={found.perPage}
                            total={found.total}
                            onPageChange={setPage}
                            onPageSizeChange={null}
                            unit={t((d) => d.pages.companiesProcurement.unit)}
                        />
                    )
                }
            >
                <ToolbarRows>
                    <ToolbarRow>
                        <SearchInput
                            value={text}
                            placeholder={t((d) => d.pages.companiesProcurement.placeholder)}
                            onChange={setText}
                        />
                    </ToolbarRow>
                    <ToolbarRow divided>
                        <PanelSelect
                            className="filter-select"
                            aria-label={t((d) => d.pages.companiesProcurement.allKinds)}
                            value={kind}
                            onValueChange={(next) => {
                                setKind(next);
                                setPage(1);
                            }}
                            icon={<Layers className="size-3.5" aria-hidden="true" />}
                            emptyLabel={t((d) => d.pages.companiesProcurement.allKinds)}
                            emptyIcon={<Layers className="size-3.5" aria-hidden="true" />}
                            options={PROCUREMENT_KINDS.map((value) => {
                                const look = PROCUREMENT_KIND_LOOK[value];

                                return {
                                    value,
                                    label: t((d) => d.companies.procurement.kinds[value] ?? value),
                                    ...(look === undefined
                                        ? {}
                                        : { icon: <look.icon className="size-3.5" aria-hidden="true" /> }),
                                };
                            })}
                        />
                        <PanelDate
                            value={from}
                            onChange={(next) => {
                                setFrom(next);
                                setPage(1);
                            }}
                            title={t((d) => d.pages.companiesProcurement.from)}
                        />
                        <PanelDate
                            value={to}
                            onChange={(next) => {
                                setTo(next);
                                setPage(1);
                            }}
                            title={t((d) => d.pages.companiesProcurement.to)}
                        />
                    </ToolbarRow>
                </ToolbarRows>

                {failure !== null ? (
                    <EmptyState
                        icon={<Gavel className="size-5" />}
                        title={t((d) => d.pages.companiesProcurement.failed)}
                        description={failure}
                    />
                ) : found === null ? (
                    <TableSkeleton />
                ) : found.records.length === 0 ? (
                    <EmptyState
                        icon={<Gavel className="size-5" />}
                        title={t((d) => d.pages.companiesProcurement.none)}
                        description={t((d) => d.pages.companiesProcurement.noneHint)}
                    />
                ) : (
                    <ProcurementTable records={found.records} />
                )}
            </Panel>
        </Page>
    );
}
