import { render } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { ACCOUNT_KINDS } from '../../../types/wallet';
import AccountKindMark from '../AccountKindMark';

function mark(kind: string): { icon: string; hue: string } {
    const { container } = render(<AccountKindMark kind={kind} />);
    const tile = container.querySelector('.bank-tile');

    return {
        icon: container.querySelector('svg')?.getAttribute('class') ?? '',
        hue: tile instanceof HTMLElement ? tile.style.getPropertyValue('--bank-hue') : '',
    };
}

describe('an account kind’s mark', () => {
    it('gives General and a holding’s account icons of their own, as the menu names them', () => {
        expect(mark('GENERAL').icon).toContain('lucide-wallet');
        expect(mark('INVESTMENTS').icon).toContain('lucide-briefcase');
    });

    it('keeps every kind apart by hue, so no two read as the same', () => {
        expect(new Set(ACCOUNT_KINDS.map((kind) => mark(kind).hue)).size).toBe(ACCOUNT_KINDS.length);
    });
});
