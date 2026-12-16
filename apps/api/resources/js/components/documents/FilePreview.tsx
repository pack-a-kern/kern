import { Download, ExternalLink, FileSpreadsheet, FileText, File as FileIcon } from 'lucide-react';
import { useEffect, useState, type JSX } from 'react';

import { Button } from '@/components/ui/button';
import { useTranslation } from '../../i18n';
import { formatBytes } from '../../lib/format';
import { decodeText, parseRows, separatorOf } from '../../lib/csvPreview';

/** The rows a statement shows inline: enough to recognise it, not the whole file. */
const ROW_LIMIT = 300;

/**
 * What is read of a text file to show it: 300 statement rows are well inside this, and no more of a large
 * file is decoded or cut into cells. The bytes are the copy the page already holds for "open in a new
 * tab" — nothing more is downloaded for the table.
 */
const READ_LIMIT_BYTES = 256 * 1024;

const SPREADSHEET = /\.(xlsx|xls|ods|csv)$/iu;

/**
 * A document that is neither an image nor a PDF, shown as well as it can be: a delimited text file — a
 * bank statement exported as CSV — as a table of its first rows, any other text as text, and anything
 * else as a card naming the file, with a download and a link to open it. Everything is rendered as text,
 * never as markup: the file is the bank's, or whoever uploaded it.
 */
export default function FilePreview(props: {
    url: string;
    mime: string;
    fileName: string;
    sizeBytes: number;
}): JSX.Element {
    const { url, mime, fileName } = props;
    const textual = isTextual(mime, fileName);
    const [content, setContent] = useState<{ text: string; separator: string | null } | null>(null);

    useEffect(() => {
        if (!textual) {
            return;
        }

        let active = true;

        void fetch(url)
            .then((response) => response.blob())
            .then((blob) => blob.slice(0, READ_LIMIT_BYTES).arrayBuffer())
            .then((bytes) => {
                if (active) {
                    const text = decodeText(bytes);

                    setContent({ text, separator: separatorOf(text) });
                }
            })
            .catch(() => {
                if (active) {
                    setContent(null);
                }
            });

        return () => {
            active = false;
        };
    }, [url, textual]);

    if (textual && content !== null) {
        return content.separator === null ? (
            <pre className="border-border bg-muted/40 max-h-[70vh] overflow-auto rounded-lg border p-3 text-xs whitespace-pre-wrap">
                {content.text}
            </pre>
        ) : (
            <CsvTable text={content.text} separator={content.separator} />
        );
    }

    return <FileCard {...props} />;
}

/** The statement as a table: its first line as the head, kept in view while the rows scroll. */
function CsvTable(props: { text: string; separator: string }): JSX.Element {
    const { t } = useTranslation();
    const { rows, truncated } = parseRows(props.text, props.separator, ROW_LIMIT + 1);
    const [head = [], ...body] = rows;
    const columns = Math.max(head.length, ...body.map((row) => row.length));

    return (
        <div className="grid gap-2">
            <div className="border-border max-h-[70vh] overflow-auto rounded-lg border">
                <table className="w-full border-collapse text-xs">
                    <thead className="bg-muted sticky top-0">
                        <tr>
                            <th className="text-muted-foreground border-border border-b px-2 py-1.5 text-right font-medium">
                                #
                            </th>
                            {Array.from({ length: columns }, (_, index) => (
                                <th
                                    key={index}
                                    className="border-border border-b px-2 py-1.5 text-left font-semibold whitespace-nowrap"
                                >
                                    {head[index] ?? ''}
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody className="divide-border divide-y">
                        {body.map((row, rowIndex) => (
                            <tr key={rowIndex} className="even:bg-muted/30">
                                <td className="text-muted-foreground px-2 py-1 text-right tabular-nums">
                                    {rowIndex + 1}
                                </td>
                                {Array.from({ length: columns }, (_, index) => (
                                    <td key={index} className="max-w-72 px-2 py-1 align-top whitespace-pre-wrap">
                                        {row[index] ?? ''}
                                    </td>
                                ))}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
            {truncated ? (
                <p className="note">
                    {t((d) => d.documentsReview.previewFirstRows).replace('{count}', String(ROW_LIMIT))}
                </p>
            ) : null}
        </div>
    );
}

/** A file not shown inline: what it is, how big, and the two ways to it. */
function FileCard(props: { url: string; fileName: string; sizeBytes: number }): JSX.Element {
    const { t, locale } = useTranslation();
    const extension = /\.([a-z0-9]{1,8})$/iu.exec(props.fileName)?.[1]?.toUpperCase() ?? '';
    const Icon = SPREADSHEET.test(props.fileName) ? FileSpreadsheet : extension === 'TXT' ? FileText : FileIcon;

    return (
        <div className="border-border bg-muted/30 flex flex-col items-center gap-3 rounded-lg border border-dashed px-6 py-10 text-center">
            <span className="bg-background border-border text-muted-foreground flex size-14 items-center justify-center rounded-xl border shadow-sm">
                <Icon className="size-7" aria-hidden="true" />
            </span>
            <div className="min-w-0">
                <p className="truncate font-semibold" title={props.fileName}>
                    {props.fileName}
                </p>
                <p className="note">
                    {[
                        extension === '' ? null : t((d) => d.documentsReview.fileKind).replace('{type}', extension),
                        formatBytes(props.sizeBytes, locale),
                    ]
                        .filter((part) => part !== null)
                        .join(' · ')}
                </p>
            </div>
            <p className="note max-w-sm">{t((d) => d.documentsReview.unsupportedPreview)}</p>
            <div className="flex flex-wrap justify-center gap-2">
                <Button size="sm" asChild>
                    <a href={props.url} download={props.fileName}>
                        <Download className="size-3.5" aria-hidden="true" />
                        {t((d) => d.documentsReview.download)}
                    </a>
                </Button>
                <Button size="sm" variant="outline" asChild>
                    <a href={props.url} target="_blank" rel="noopener noreferrer">
                        <ExternalLink className="size-3.5" aria-hidden="true" />
                        {t((d) => d.documentsReview.openInNewTab)}
                    </a>
                </Button>
            </div>
        </div>
    );
}

/** Text a page can read: a text type, or a statement's usual extension when the type was not sent. */
function isTextual(mime: string, fileName: string): boolean {
    return (
        mime.startsWith('text/') ||
        mime === 'application/csv' ||
        ((mime === '' || mime === 'application/octet-stream') && /\.(csv|txt|tsv)$/iu.test(fileName))
    );
}
