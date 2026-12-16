import { describe, expect, it } from 'vitest';
import { textParts } from '../lawLinks';

describe('textParts', () => {
    it('links a www. address, leaving the punctuation after it in the text', () => {
        expect(textParts('pe website-ul Banca - www.banca-exemplu.ro/mfp;')).toEqual([
            { kind: 'text', text: 'pe website-ul Banca - ' },
            { kind: 'link', text: 'www.banca-exemplu.ro/mfp', href: 'https://www.banca-exemplu.ro/mfp' },
            { kind: 'text', text: ';' },
        ]);
    });

    it('links http and https addresses as written, several in one text', () => {
        const parts = textParts('vezi http://finante-exemplu.ro/x, apoi https://www.bursa-exemplu.ro/a?b=1.');

        expect(parts.filter((part) => part.kind === 'link').map((part) => part.text)).toEqual([
            'http://finante-exemplu.ro/x',
            'https://www.bursa-exemplu.ro/a?b=1',
        ]);
        expect(parts.at(-1)).toEqual({ kind: 'text', text: '.' });
    });

    it('keeps a bracket the address opened, and drops one the sentence did', () => {
        expect(textParts('(la https://x.ro/a_(b))').map((part) => part.text)).toEqual([
            '(la ',
            'https://x.ro/a_(b)',
            ')',
        ]);
        expect(textParts('(www.x.ro)').map((part) => part.text)).toEqual(['(', 'www.x.ro', ')']);
    });

    it('never makes a link of anything but http(s), and leaves a text without addresses whole', () => {
        expect(textParts('javascript:alert(1) data:text/html,x')).toEqual([
            { kind: 'text', text: 'javascript:alert(1) data:text/html,x' },
        ]);
        expect(textParts('Articolul 1')).toEqual([{ kind: 'text', text: 'Articolul 1' }]);
        expect(textParts('')).toEqual([]);
    });

    it('leaves as text an address that reads as one site and opens another', () => {
        expect(textParts('vezi https://example.ro@example.com/x')).toEqual([
            { kind: 'text', text: 'vezi https://example.ro@example.com/x' },
        ]);
    });
});
