import { cleanup, fireEvent, render } from '@testing-library/react';
import { afterEach, describe, expect, it } from 'vitest';
import { InstrumentMark } from '../InstrumentMark';

afterEach(() => {
    cleanup();
});

describe('InstrumentMark', () => {
    it('shows the logo kept for it', () => {
        const { container } = render(
            <InstrumentMark logoUrl="/api/v1/investments/coins/example-coin/logo" code="EXC" />,
        );

        expect(container.querySelector('img')?.getAttribute('src')).toBe('/api/v1/investments/coins/example-coin/logo');
    });

    it('shows its code’s first two letters when no logo is kept', () => {
        const { container } = render(<InstrumentMark logoUrl={null} code="e.x-c" />);

        expect(container.querySelector('img')).toBeNull();
        expect(container.textContent).toBe('EX');
    });

    it('falls back to the letters when the logo fails to load', () => {
        const { container } = render(<InstrumentMark logoUrl="/missing" code="EXC" />);
        const image = container.querySelector('img');

        expect(image).not.toBeNull();
        fireEvent.error(image as HTMLImageElement);

        expect(container.querySelector('img')).toBeNull();
        expect(container.textContent).toBe('EX');
    });
});
