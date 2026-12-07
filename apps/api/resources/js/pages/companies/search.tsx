import { Link } from '@inertiajs/react';
import { Activity, Building2, Hash, Landmark, MapPin, Search } from 'lucide-react';
import { useRef, useState, type JSX } from 'react';

import { searchCompanies } from '../../api/companiesApi';
import CompanyStatus from '../../components/companies/CompanyStatus';
import {
    CellLabel,
    DataTable,
    EmptyState,
    Page,
    Panel,
    PanelButton,
    SearchInput,
    TableSkeleton,
    Toolbar,
} from '../../components/panel';
import { useTranslation } from '../../i18n';
import { describeApiFailure } from '../../lib/apiErrors';
import type { CompanySummary } from '../../types/companyRegister';

/**
 * Find a company: by name — spelling forgiven, diacritics or not — or by CUI, with or without "RO". The
 * search runs when asked, not on every key: each is a read over four million rows.
 */
export default function CompaniesSearch(): JSX.Element {
    const { t } = useTranslation();
    const [term, setTerm] = useState('');
    const [results, setResults] = useState<CompanySummary[] | null>(null);
    const [searching, setSearching] = useState(false);
    const [failure, setFailure] = useState<string | null>(null);
    // Each search's number: only the latest one's answer is shown, whatever order the answers arrive in.
    const latest = useRef(0);

    // From the form (Enter in the box) and from the button, which is never a submit button of its own.
    async function search(event: { preventDefault: () => void }): Promise<void> {
        event.preventDefault();
        const wanted = term.trim();

        if (wanted === '') {
            return;
        }

        const mine = ++latest.current;
        setSearching(true);
        setFailure(null);

        try {
            const found = await searchCompanies(wanted);
            if (mine === latest.current) {
                setResults(found);
            }
        } catch (cause: unknown) {
            if (mine === latest.current) {
                setResults(null);
                setFailure(describeApiFailure(cause, t));
            }
        } finally {
            if (mine === latest.current) {
                setSearching(false);
            }
        }
    }

    return (
        <Page title={t((d) => d.pages.companiesSearch.title)} lede={t((d) => d.pages.companiesSearch.description)}>
            <Panel title={t((d) => d.pages.companiesSearch.panelTitle)} icon={<Building2 className="size-4" />} flush>
                <form onSubmit={(event) => void search(event)}>
                    <Toolbar>
                        <SearchInput
                            value={term}
                            placeholder={t((d) => d.pages.companiesSearch.placeholder)}
                            onChange={setTerm}
                        />
                        <PanelButton
                            primary
                            inline
                            disabled={searching || term.trim() === ''}
                            onClick={(event) => void search(event)}
                        >
                            <Search className="size-3.5" aria-hidden="true" />
                            {t((d) => d.pages.companiesSearch.submit)}
                        </PanelButton>
                    </Toolbar>
                </form>

                {searching ? (
                    <TableSkeleton />
                ) : failure !== null ? (
                    <EmptyState
                        icon={<Search className="size-5" />}
                        title={t((d) => d.pages.companiesSearch.failed)}
                        description={failure}
                    />
                ) : results === null ? (
                    <EmptyState
                        icon={<Search className="size-5" />}
                        title={t((d) => d.pages.companiesSearch.idleTitle)}
                        description={t((d) => d.pages.companiesSearch.idleHint)}
                    />
                ) : results.length === 0 ? (
                    <EmptyState icon={<Search className="size-5" />} title={t((d) => d.pages.companiesSearch.none)} />
                ) : (
                    <DataTable
                        stacked
                        head={
                            <>
                                <th>{t((d) => d.pages.companiesSearch.columns.company)}</th>
                                <th>{t((d) => d.pages.companiesSearch.columns.cui)}</th>
                                <th>{t((d) => d.pages.companiesSearch.columns.status)}</th>
                                <th>{t((d) => d.pages.companiesSearch.columns.place)}</th>
                                <th>{t((d) => d.pages.companiesSearch.columns.caen)}</th>
                            </>
                        }
                    >
                        {results.map((company) => (
                            <tr key={company.cui}>
                                <td className="col-primary">
                                    <Link href={`/companies/${company.cui}`} className="font-semibold hover:underline">
                                        {company.name}
                                    </Link>
                                    {company.regCom !== null && <div className="note mono">{company.regCom}</div>}
                                </td>
                                <td className="mono">
                                    <CellLabel icon={<Hash className="size-3.5" aria-hidden="true" />}>
                                        {t((d) => d.pages.companiesSearch.columns.cui)}
                                    </CellLabel>
                                    {company.cui}
                                </td>
                                <td>
                                    <CellLabel icon={<Activity className="size-3.5" aria-hidden="true" />}>
                                        {t((d) => d.pages.companiesSearch.columns.status)}
                                    </CellLabel>
                                    <CompanyStatus status={company.status} />
                                </td>
                                <td>
                                    <CellLabel icon={<MapPin className="size-3.5" aria-hidden="true" />}>
                                        {t((d) => d.pages.companiesSearch.columns.place)}
                                    </CellLabel>
                                    {[company.localityName, company.countyName]
                                        .filter((part) => part !== null)
                                        .join(', ') || '—'}
                                </td>
                                <td className="mono">
                                    <CellLabel icon={<Landmark className="size-3.5" aria-hidden="true" />}>
                                        {t((d) => d.pages.companiesSearch.columns.caen)}
                                    </CellLabel>
                                    {company.caenCode ?? '—'}
                                </td>
                            </tr>
                        ))}
                    </DataTable>
                )}
            </Panel>
        </Page>
    );
}
