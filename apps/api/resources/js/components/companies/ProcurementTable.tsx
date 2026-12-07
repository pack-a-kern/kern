import { CalendarDays, Coins, Landmark, Trophy, TriangleAlert } from 'lucide-react';
import type { JSX } from 'react';

import { CellLabel, DataTable, Pill } from '../panel';
import { useTranslation } from '../../i18n';
import { formatDate, formatMinor } from '../../lib/format';
import { PROCUREMENT_KIND_LOOK } from '../../lib/procurementKinds';
import { cn } from '../../lib/utils';
import type { ProcurementRecord } from '../../types/companyRegister';

/**
 * Contracts and direct acquisitions as a table: when, what, who bought it, who won it, for how much. The same
 * on a company's page and on the procurement list. A value SEAP published that does not add up is shown, and
 * marked as such, rather than corrected or hidden.
 */
export default function ProcurementTable({ records }: { records: ProcurementRecord[] }): JSX.Element {
    const { t, locale } = useTranslation();

    return (
        <DataTable
            stacked
            head={
                <>
                    <th>{t((d) => d.companies.procurement.columns.date)}</th>
                    <th>{t((d) => d.companies.procurement.columns.title)}</th>
                    <th>{t((d) => d.companies.procurement.columns.authority)}</th>
                    <th>{t((d) => d.companies.procurement.columns.winners)}</th>
                    <th className="col-figure">{t((d) => d.companies.procurement.columns.value)}</th>
                </>
            }
        >
            {records.map((record) => {
                const look = PROCUREMENT_KIND_LOOK[record.kind];

                return (
                    <tr key={`${record.kind}:${String(record.id)}`}>
                        <td className="whitespace-nowrap">
                            <CellLabel icon={<CalendarDays className="size-3.5" aria-hidden="true" />}>
                                {t((d) => d.companies.procurement.columns.date)}
                            </CellLabel>
                            {record.date === null ? '—' : formatDate(record.date, locale)}
                        </td>
                        <td className="col-primary">
                            <div className="font-semibold">{record.title ?? record.number ?? '—'}</div>
                            <div className="mt-1 flex flex-wrap items-center gap-1.5">
                                <Pill className={cn('tone', look?.tone ?? 'tone-plain')}>
                                    {look === undefined ? null : <look.icon aria-hidden="true" />}
                                    {t((d) => d.companies.procurement.kinds[record.kind] ?? record.kind)}
                                </Pill>
                                {record.cpvLabel === null ? null : <span className="note">{record.cpvLabel}</span>}
                            </div>
                        </td>
                        <td>
                            <CellLabel icon={<Landmark className="size-3.5" aria-hidden="true" />}>
                                {t((d) => d.companies.procurement.columns.authority)}
                            </CellLabel>
                            {record.authority?.name ?? '—'}
                        </td>
                        <td>
                            <CellLabel icon={<Trophy className="size-3.5" aria-hidden="true" />}>
                                {t((d) => d.companies.procurement.columns.winners)}
                            </CellLabel>
                            {record.winners.length === 0 ? '—' : record.winners.map((winner) => winner.name).join(', ')}
                        </td>
                        <td className="col-figure">
                            <CellLabel icon={<Coins className="size-3.5" aria-hidden="true" />}>
                                {t((d) => d.companies.procurement.columns.value)}
                            </CellLabel>
                            {formatMinor(record.valueBani, 'RON', locale)}
                            {record.valueSuspect && (
                                <span title={t((d) => d.companies.procurement.valueSuspect)}>
                                    <TriangleAlert
                                        className="ml-1 inline size-3.5 text-amber-600"
                                        aria-label={t((d) => d.companies.procurement.valueSuspect)}
                                    />
                                </span>
                            )}
                        </td>
                    </tr>
                );
            })}
        </DataTable>
    );
}
