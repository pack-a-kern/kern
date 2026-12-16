/**
 * Web addresses written into a law's text, its provisions and its tables — "pe website-ul băncii - www.banca-exemplu.ro/mfp;" — found so they can be
 * followed. Only `http://`, `https://` and `www.` are read as addresses, and only an `http(s)` link is
 * ever made: nothing in a text can become a `javascript:` or `data:` link. The punctuation a sentence
 * closes with stays out of the address; a closing bracket is kept only when the address opened one.
 */

export type TextPart = { kind: 'text'; text: string } | { kind: 'link'; text: string; href: string };

const ADDRESS = /\b(?:https?:\/\/|www\.)[^\s<>"«»]+/giu;

const CLOSING = /[.,;:!?'"’”)\]]+$/u;

export function textParts(text: string): TextPart[] {
    const parts: TextPart[] = [];
    let from = 0;

    for (const match of text.matchAll(ADDRESS)) {
        const start = match.index;
        const address = trimmed(match[0]);
        const href = linkTo(address);

        if (href === null) {
            continue;
        }

        if (start > from) {
            parts.push({ kind: 'text', text: text.slice(from, start) });
        }

        parts.push({ kind: 'link', text: address, href });
        from = start + address.length;
    }

    if (from < text.length) {
        parts.push({ kind: 'text', text: text.slice(from) });
    }

    return parts;
}

/** The address without the punctuation after it — "www.banca-exemplu.ro/mfp;" is "www.banca-exemplu.ro/mfp". */
function trimmed(found: string): string {
    let address = found.replace(CLOSING, '');
    const tail = found.slice(address.length);

    // "(vezi https://x.ro/a_(b))" — a bracket the address opened is the address's own.
    if (tail.startsWith(')') && count(address, '(') > count(address, ')')) {
        address += ')';
    }

    return address;
}

function count(text: string, character: string): number {
    return text.split(character).length - 1;
}

/** An `http(s)` address to open, or null for one that does not read as one. */
function linkTo(address: string): string | null {
    try {
        const url = new URL(/^https?:\/\//iu.test(address) ? address : `https://${address}`);

        // A user name or password before the host — `https://known.ro@elsewhere.example` — makes the text
        // read as one site while the link opens another; such an address stays plain text.
        if (url.username !== '' || url.password !== '') {
            return null;
        }

        return url.protocol === 'http:' || url.protocol === 'https:' ? url.href : null;
    } catch {
        return null;
    }
}
