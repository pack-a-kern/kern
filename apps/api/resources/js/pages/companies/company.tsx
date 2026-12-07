import { Link } from '@inertiajs/react';
import {
    ArrowLeft,
    Building2,
    CalendarDays,
    FileText,
    Gavel,
    Hash,
    Landmark,
    MapPin,
    Receipt,
    Scale,
    TrendingUp,
} from 'lucide-react';
import { useEffect, useState, type JSX } from 'react';

import { getCompanyProfile } from '../../api/companiesApi';
import CompanyStatus from '../../components/companies/CompanyStatus';
import ProcurementTable from '../../components/companies/ProcurementTable';
import {
    DataTable,
    EmptyState,
    Facts,
    Page,
    Panel,
    Pill,
    Row,
    RowList,
    Stat,
    StatGrid,
    Status,
} from '../../components/panel';
import { Skeleton } from '../../components/ui/skeleton';
import { useTranslation } from '../../i18n';
import { describeApiFailure } from '../../lib/apiErrors';
import { formatAmount, formatDate, formatMinor, formatNumber } from '../../lib/format';
import { ApiError } from '../../lib/http';
import { cn } from '../../lib/utils';
import type { CompanyProfile, TaxStatus } from '../../types/companyRegister';

/** A figure in lei as the Ministry published it; a dash where the year has none. */
function lei(value: number | null, locale: string): string {
    return value === null ? '—' : formatAmount(value, 'RON', locale);
}

/** One company's public record: who it is, where it stands with ANAF, its yearly accounts, its public contracts. */
export default function CompanyPage({ cui }: { cui: string }): JSX.Element {
    const { t } = useTranslation();
    // Each answer is kept with the CUI it is for, and shown only while that CUI is the page's: a visit to another
    // company reuses this page, and nothing of the last one may stay on screen while the next one loads.
    const [loaded, setLoaded] = useState<{ cui: string; profile: CompanyProfile } | null>(null);
    const [failed, setFailed] = useState<{ cui: string; missing: boolean; message: string } | null>(null);
    const profile = loaded?.cui === cui ? loaded.profile : null;
    const failure = failed?.cui === cui ? failed : null;

    useEffect(() => {
        let active = true;

        getCompanyProfile(cui).then(
            (answer) => {
                if (active) {
                    setLoaded({ cui, profile: answer });
                }
            },
            (cause: unknown) => {
                if (active) {
                    setFailed({
                        cui,
                        missing: cause instanceof ApiError && cause.status === 404,
                        message: describeApiFailure(cause, t),
                    });
                }
            },
        );

        return () => {
            active = false;
        };
    }, [cui, t]);

    // The way back is the panel's own mark, as on every detail page.
    const back = (
        <Link
            href="/companies/search"
            className="grid size-full place-items-center"
            aria-label={t((d) => d.pages.companyProfile.back)}
        >
            <ArrowLeft className="size-4" aria-hidden="true" />
        </Link>
    );

    if (failure !== null) {
        return (
            <Page title={t((d) => d.pages.companyProfile.title)}>
                <Panel icon={back} title={t((d) => d.pages.companyProfile.identity)}>
                    <EmptyState
                        icon={<Building2 className="size-5" />}
                        title={
                            failure.missing
                                ? t((d) => d.pages.companyProfile.missing).replace('{cui}', cui)
                                : t((d) => d.pages.companyProfile.failed)
                        }
                        {...(failure.missing ? {} : { description: failure.message })}
                    />
                </Panel>
            </Page>
        );
    }

    if (profile === null) {
        return (
            <Page title={t((d) => d.pages.companyProfile.title)}>
                <Panel icon={back} title={t((d) => d.pages.companyProfile.identity)}>
                    <Skeleton className="h-40 w-full" />
                </Panel>
            </Page>
        );
    }

    return (
        <Page title={profile.company.name} lede={`${t((d) => d.pages.companyProfile.cui)} ${profile.company.cui}`}>
            <Identity profile={profile} back={back} />
            <Overview profile={profile} />
            <TaxStanding status={profile.taxStatus} />
            <Accounts profile={profile} />
            <Contracts profile={profile} />
        </Page>
    );
}

function Identity({ profile, back }: { profile: CompanyProfile; back: JSX.Element }): JSX.Element {
    const { t, locale } = useTranslation();
    const company = profile.company;
    const place = [company.address, company.localityName, company.countyName]
        .filter((part) => part !== null)
        .join(', ');

    return (
        <Panel title={company.name} description={t((d) => d.pages.companyProfile.identity)} icon={back}>
            <div className="space-y-4">
                <div className="flex flex-wrap gap-1.5">
                    <CompanyStatus status={company.status} />
                    {company.legalForm === null ? null : (
                        <Pill className={cn('tone', 'tone-violet')}>
                            <Scale aria-hidden="true" />
                            {company.legalForm}
                        </Pill>
                    )}
                    {company.countyName === null ? null : (
                        <Pill className={cn('tone', 'tone-teal')}>
                            <MapPin aria-hidden="true" />
                            {company.countyName}
                        </Pill>
                    )}
                    {company.caenCode === null ? null : (
                        <Pill tone="accent">
                            <Landmark aria-hidden="true" />
                            {`CAEN ${company.caenCode}`}
                        </Pill>
                    )}
                </div>
                <Facts
                    items={[
                        { icon: Hash, label: t((d) => d.pages.companyProfile.cui), value: company.cui, mono: true },
                        company.regCom === null
                            ? null
                            : {
                                  icon: FileText,
                                  label: t((d) => d.pages.companyProfile.regCom),
                                  value: company.regCom,
                                  mono: true,
                              },
                        company.legalForm === null
                            ? null
                            : {
                                  icon: Scale,
                                  label: t((d) => d.pages.companyProfile.legalForm),
                                  value: company.legalForm,
                              },
                        place === ''
                            ? null
                            : { icon: MapPin, label: t((d) => d.pages.companyProfile.address), value: place },
                        company.registeredAt === null
                            ? null
                            : {
                                  icon: CalendarDays,
                                  label: t((d) => d.pages.companyProfile.registeredAt),
                                  value: formatDate(company.registeredAt, locale),
                              },
                        company.caenCode === null
                            ? null
                            : {
                                  icon: Landmark,
                                  label: t((d) => d.pages.companyProfile.caen),
                                  value:
                                      company.caenLabel === null
                                          ? company.caenCode
                                          : `${company.caenCode} – ${company.caenLabel}`,
                              },
                    ]}
                />
            </div>
        </Panel>
    );
}

/** The figures a reader comes for, before the detail: the latest year's accounts, the contracts won, the court. */
function Overview({ profile }: { profile: CompanyProfile }): JSX.Element {
    const { t, locale } = useTranslation();
    const latest = profile.financialYears.at(-1) ?? null;

    return (
        <StatGrid>
            <Stat
                icon={<TrendingUp className="size-4" />}
                label={
                    latest === null
                        ? t((d) => d.pages.companyProfile.turnover)
                        : t((d) => d.pages.companyProfile.turnoverIn).replace('{year}', String(latest.fiscalYear))
                }
                value={lei(latest?.turnoverLei ?? null, locale)}
            />
            <Stat
                icon={<Building2 className="size-4" />}
                label={t((d) => d.pages.companyProfile.employees)}
                value={latest === null || latest.employees === null ? '—' : formatNumber(latest.employees, locale)}
            />
            <Stat
                icon={<Gavel className="size-4" />}
                label={t((d) => d.pages.companyProfile.contractsWon)}
                value={formatNumber(profile.procurement?.contractsCount ?? 0, locale)}
                {...(profile.procurement === null
                    ? {}
                    : { sub: formatMinor(profile.procurement.totalValueBani, 'RON', locale) })}
            />
            <Stat
                icon={<Scale className="size-4" />}
                label={t((d) => d.pages.companyProfile.courtCases)}
                value={formatNumber(profile.courtCasesCount, locale)}
            />
        </StatGrid>
    );
}

/** A yes or a no from ANAF; a dash where it did not say. */
function Answer({ value }: { value: boolean | null }): JSX.Element {
    const { t } = useTranslation();

    if (value === null) {
        return <Status tone="idle">—</Status>;
    }

    return (
        <Status tone={value ? 'ok' : 'idle'}>
            {value ? t((d) => d.pages.companyProfile.yes) : t((d) => d.pages.companyProfile.no)}
        </Status>
    );
}

function TaxStanding({ status }: { status: TaxStatus | null }): JSX.Element {
    const { t, locale } = useTranslation();

    return (
        <Panel
            title={t((d) => d.pages.companyProfile.taxTitle)}
            icon={<Receipt className="size-4" />}
            description={
                status === null
                    ? t((d) => d.pages.companyProfile.taxNeverChecked)
                    : t((d) => d.pages.companyProfile.taxCheckedAt).replace(
                          '{date}',
                          formatDate(status.checkedAt.slice(0, 10), locale),
                      )
            }
        >
            {status === null ? (
                <EmptyState
                    icon={<Receipt className="size-5" />}
                    title={t((d) => d.pages.companyProfile.taxNeverChecked)}
                />
            ) : !status.found ? (
                <EmptyState
                    icon={<Receipt className="size-5" />}
                    title={t((d) => d.pages.companyProfile.taxNotFound)}
                />
            ) : (
                <RowList>
                    <Row
                        title={t((d) => d.pages.companyProfile.vatPayer)}
                        {...(status.vatSince === null ? {} : { subtitle: formatDate(status.vatSince, locale) })}
                    >
                        <Answer value={status.vatPayer} />
                    </Row>
                    <Row
                        title={t((d) => d.pages.companyProfile.inactive)}
                        {...(status.inactiveSince === null
                            ? {}
                            : { subtitle: formatDate(status.inactiveSince, locale) })}
                    >
                        <Status tone={status.inactive === true ? 'bad' : 'idle'}>
                            {status.inactive === null
                                ? '—'
                                : status.inactive
                                  ? t((d) => d.pages.companyProfile.yes)
                                  : t((d) => d.pages.companyProfile.no)}
                        </Status>
                    </Row>
                    <Row title={t((d) => d.pages.companyProfile.cashVat)}>
                        <Answer value={status.cashVat} />
                    </Row>
                    <Row title={t((d) => d.pages.companyProfile.splitVat)}>
                        <Answer value={status.splitVat} />
                    </Row>
                    <Row title={t((d) => d.pages.companyProfile.efactura)}>
                        <Answer value={status.efactura} />
                    </Row>
                </RowList>
            )}
        </Panel>
    );
}

/** Every year filed, newest first: the figures as the Ministry published them, implausible ones included. */
function Accounts({ profile }: { profile: CompanyProfile }): JSX.Element {
    const { t, locale } = useTranslation();
    const years = [...profile.financialYears].reverse();

    return (
        <Panel
            title={t((d) => d.pages.companyProfile.accountsTitle)}
            description={t((d) => d.pages.companyProfile.accountsDescription)}
            icon={<TrendingUp className="size-4" />}
            flush
        >
            {years.length === 0 ? (
                <EmptyState
                    icon={<TrendingUp className="size-5" />}
                    title={t((d) => d.pages.companyProfile.accountsNone)}
                />
            ) : (
                <DataTable
                    stacked
                    head={
                        <>
                            <th>{t((d) => d.pages.companyProfile.columns.year)}</th>
                            <th className="text-right">{t((d) => d.pages.companyProfile.columns.turnover)}</th>
                            <th className="text-right">{t((d) => d.pages.companyProfile.columns.profit)}</th>
                            <th className="text-right">{t((d) => d.pages.companyProfile.columns.equity)}</th>
                            <th className="text-right">{t((d) => d.pages.companyProfile.columns.employees)}</th>
                        </>
                    }
                >
                    {years.map((year) => (
                        <tr key={year.fiscalYear}>
                            <td className="col-primary mono">{year.fiscalYear}</td>
                            <td className="mono text-right">{lei(year.turnoverLei, locale)}</td>
                            <td className="mono text-right">
                                {year.netLossLei !== null && year.netLossLei > 0
                                    ? `−${lei(year.netLossLei, locale)}`
                                    : lei(year.netProfitLei, locale)}
                            </td>
                            <td className="mono text-right">{lei(year.equityLei, locale)}</td>
                            <td className="col-end mono text-right">
                                {year.employees === null ? '—' : formatNumber(year.employees, locale)}
                            </td>
                        </tr>
                    ))}
                </DataTable>
            )}
        </Panel>
    );
}

function Contracts({ profile }: { profile: CompanyProfile }): JSX.Element {
    const { t } = useTranslation();

    return (
        <Panel
            title={t((d) => d.pages.companyProfile.contractsTitle)}
            description={t((d) => d.pages.companyProfile.contractsDescription)}
            icon={<Gavel className="size-4" />}
            flush
        >
            {profile.recentProcurement.length === 0 ? (
                <EmptyState
                    icon={<Gavel className="size-5" />}
                    title={t((d) => d.pages.companyProfile.contractsNone)}
                />
            ) : (
                <ProcurementTable records={profile.recentProcurement} />
            )}
        </Panel>
    );
}
