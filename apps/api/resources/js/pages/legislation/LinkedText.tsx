import type { JSX } from 'react';
import { textParts } from '../../lib/lawLinks';

/**
 * A law's text with the web addresses in it made links, each opening in a new tab (`noopener noreferrer`:
 * the page it opens gets no handle on this one). Everything else is the text as given.
 */
export function LinkedText({ text }: { text: string }): JSX.Element {
    return (
        <>
            {textParts(text).map((part, index) =>
                part.kind === 'link' ? (
                    <a
                        key={index}
                        className="text-info break-all underline underline-offset-2"
                        href={part.href}
                        target="_blank"
                        rel="noopener noreferrer"
                    >
                        {part.text}
                    </a>
                ) : (
                    part.text
                ),
            )}
        </>
    );
}
