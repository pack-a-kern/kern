import { cleanup, render } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import { SectionBody } from '../LawArticle';

afterEach(cleanup);

describe('a table printed in a law', () => {
    it('reads terms as label and value under a title across them', () => {
        const { container } = render(
            <SectionBody
                text="[[table:1]]"
                tables={[
                    {
                        rows: [
                            ['ELEMENTE GENERALE'],
                            ['Valoarea nominală a unui titlu de stat', '1 leu'],
                            ['Agent de plată', 'Un text lung, de câteva rânduri, care se rupe în celula lui.'],
                        ],
                        spans: [],
                    },
                ]}
            />,
        );
        const table = container.querySelector('table');
        const title = container.querySelector('th');

        expect(table?.className).toContain('law-table');
        expect(table?.className).toContain('is-pairs');
        expect(title?.textContent).toBe('ELEMENTE GENERALE');
        expect(title?.getAttribute('colspan')).toBe('2');
    });

    it('spans a one-cell row in the body across every column', () => {
        const { container } = render(
            <SectionBody
                text="[[table:1]]"
                tables={[
                    {
                        rows: [
                            ['De la', 'Până la', 'Rata'],
                            ['RAMBURSARE'],
                            ['1 ianuarie 2027', '31 decembrie 2027', '6%'],
                        ],
                        spans: [],
                    },
                ]}
            />,
        );
        const band = container.querySelector('td.is-band');

        expect(band?.textContent).toBe('RAMBURSARE');
        expect(band?.getAttribute('colspan')).toBe('3');
        expect(container.querySelector('table')?.className).not.toContain('is-pairs');
    });
});
