import type { JSX } from 'react';
import { ExternalLink, FileText } from 'lucide-react';

import { Popover, PopoverContent, PopoverTrigger } from '../ui/popover';
import { useTranslation } from '../../i18n';
import type { SourceLine } from '../../types/wallet';

/**
 * The bank's own line behind an imported transaction, one click from the row.
 *
 * What the ledger shows is what the import made of the line — a description chosen from its cells,
 * a payee read out of them. When that reads wrong, the question is always "what did the bank
 * actually say?", and the answer was already on the page: every row of the list arrives with its
 * line, and nothing showed it.
 *
 * Every field under the file's own column names where the import kept them, in the file's order;
 * the three the import read out where it did not, for lines imported before the fields were kept.
 */
export default function StatementLine({ line }: { line: SourceLine }): JSX.Element {
    const { t } = useTranslation();
    const words = t((d) => d.pages.walletTransactions.statementLine);
    const row = String(line.rowNumber);

    const fields =
        line.fields.length > 0
            ? line.fields
            : [
                  { name: words.description, value: line.description },
                  { name: words.counterparty, value: line.counterparty },
                  { name: words.reference, value: line.reference },
              ].flatMap((field) =>
                  field.value === null || field.value === '' ? [] : [{ ...field, value: field.value }],
              );

    return (
        <Popover>
            <PopoverTrigger asChild>
                <button type="button" className="note mt-0.5 inline-flex items-center gap-1 hover:underline">
                    <FileText className="size-3 shrink-0" aria-hidden="true" />
                    {words.open.replace('{row}', row)}
                </button>
            </PopoverTrigger>
            <PopoverContent align="start" className="w-96 max-w-[calc(100vw-2rem)]">
                <div className="min-w-0">
                    <p className="font-medium">{words.title}</p>
                    <p className="note truncate" title={line.fileName ?? undefined}>
                        {[line.fileName, words.row.replace('{row}', row)].filter((part) => part !== null).join(' · ')}
                    </p>
                </div>
                {fields.length === 0 ? null : (
                    <dl className="grid grid-cols-[minmax(0,auto)_minmax(0,1fr)] gap-x-3 gap-y-1.5 text-xs">
                        {fields.map((field) => (
                            <div key={field.name} className="contents">
                                <dt className="text-muted-foreground max-w-36 truncate" title={field.name}>
                                    {field.name}
                                </dt>
                                <dd className="break-words whitespace-pre-wrap">{field.value}</dd>
                            </div>
                        ))}
                    </dl>
                )}
                {line.documentId === null ? null : (
                    <a
                        className="note inline-flex items-center gap-1 underline"
                        href={`/documents/${encodeURIComponent(line.documentId)}/review`}
                    >
                        <ExternalLink className="size-3 shrink-0" aria-hidden="true" />
                        {words.openDocument}
                    </a>
                )}
            </PopoverContent>
        </Popover>
    );
}
