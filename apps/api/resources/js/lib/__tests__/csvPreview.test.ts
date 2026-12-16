import { describe, expect, it } from 'vitest';
import { decodeText, parseRows, separatorOf } from '../csvPreview';

describe('a statement read for showing', () => {
    it('finds the separator the lines share, and none in plain text', () => {
        expect(separatorOf('Data;Suma;Detalii\n01.03.2026;-12,50;Plata, card\n')).toBe(';');
        expect(separatorOf('date,amount\n2026-03-01,12.50\n')).toBe(',');
        expect(separatorOf('a\tb\tc\n1\t2\t3')).toBe('\t');
        expect(separatorOf('Just a note.\nAnother line.')).toBeNull();
    });

    it('keeps a quoted cell whole across separators and line breaks, a doubled quote as one', () => {
        expect(parseRows('a;"b;c";"say ""hi"""\r\n"two\nlines";x;y\n\n', ';', 10)).toEqual({
            rows: [
                ['a', 'b;c', 'say "hi"'],
                ['two\nlines', 'x', 'y'],
            ],
            truncated: false,
        });
    });

    it('stops at the limit and says so', () => {
        expect(parseRows('1\n2\n3\n4', ';', 2)).toEqual({ rows: [['1'], ['2']], truncated: true });
        expect(parseRows('1\n2', ';', 2)).toEqual({ rows: [['1'], ['2']], truncated: false });
    });

    it('reads UTF-8 without its mark, and an older Windows-1250 export as it was meant', () => {
        expect(decodeText(new TextEncoder().encode('\uFEFFȘcoală').buffer)).toBe('Școală');
        // "Plată" in Windows-1250: ă is 0xE3 — not a valid UTF-8 sequence on its own.
        expect(decodeText(new Uint8Array([0x50, 0x6c, 0x61, 0x74, 0xe3]).buffer)).toBe('Plată');
    });
});
