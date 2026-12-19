import { cleanup, render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import type { Instrument } from '../../../types/investments';
import { OpenOffersCard } from '../OpenOffersCard';

const listOpenOffers = vi.fn<() => Promise<Instrument[]>>();

vi.mock('../../../api/investmentsApi', () => ({
    listOpenOffers: () => listOpenOffers(),
}));

vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, className }: { href: string; children: ReactNode; className?: string }) => (
        <a href={href} className={className}>
            {children}
        </a>
    ),
    router: { visit: vi.fn() },
}));

function bond(symbol: string, currency: string, rate: string, overrides: Partial<Instrument> = {}): Instrument {
    return {
        id: `id-${symbol}`,
        kind: 'GOVERNMENT_BOND',
        programme: 'FIDELIS',
        isin: null,
        symbol,
        ticker: null,
        marketRank: null,
        issueCode: null,
        name: `FIDELIS ${symbol}`,
        issuer: 'Example issuer',
        currency,
        faceValue: '100',
        ratePercent: rate,
        issueDate: '2026-12-28',
        maturityDate: '2028-12-28',
        offerStartsOn: '2026-12-15',
        offerEndsOn: '2026-12-22',
        status: 'ON_OFFER',
        subscribedValueMinor: null,
        subscriptions: null,
        latestPrice: null,
        maturesIn: { value: 2, unit: 'year' },
        logoUrl: null,
        ...overrides,
    };
}

beforeEach(() => {
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date(2026, 11, 19, 12, 0));
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
    listOpenOffers.mockReset();
});

describe('OpenOffersCard', () => {
    it('lists each bond open to subscribe, links it, marks the highest rate in each currency, and says when it closes', async () => {
        listOpenOffers.mockResolvedValue([
            bond('R2812A', 'RON', '6.75'),
            bond('R2812B', 'RON', '7.75'),
            bond('R2912AE', 'EUR', '4.60'),
        ]);

        render(<OpenOffersCard />);

        expect(await screen.findByText('R2812A')).toHaveAttribute('href', '/investments/id-R2812A');
        expect(screen.getByText('Government bonds')).toBeInTheDocument();
        expect(screen.getByText('3 issues available for subscription')).toBeInTheDocument();
        expect(screen.getByText('3 days left')).toBeInTheDocument();
        // Day 5 of the 8 the round is open: 15 to 22 December.
        expect(screen.getByRole('progressbar')).toHaveAttribute('aria-valuenow', '5');
        expect(screen.getByText('2 issues')).toBeInTheDocument();
        expect(screen.getByText('1 issue')).toBeInTheDocument();
        expect(screen.getAllByText('2 yr')).toHaveLength(3);
        // The highest coupon of each currency in green: the leu's 7.75 and the euro's only one.
        expect(screen.getByText('7.75%').className).toContain('text-success');
        expect(screen.getByText('4.60%').className).toContain('text-success');
        expect(screen.getByText('6.75%').className).not.toContain('text-success');
        // One programme: its name is the card's to say, not a heading of its own.
        expect(screen.queryByText('FIDELIS')).toBeNull();
    });

    it('sets each programme open on its own window, under its name, in the one card', async () => {
        listOpenOffers.mockResolvedValue([
            bond('R2812A', 'RON', '6.75'),
            bond('0229', 'RON', '7.00', {
                programme: 'TEZAUR',
                symbol: null,
                issueCode: '0229',
                offerStartsOn: '2026-12-01',
                offerEndsOn: '2026-12-30',
            }),
        ]);

        render(<OpenOffersCard />);

        expect(await screen.findByText('FIDELIS')).toBeInTheDocument();
        expect(screen.getByText('TEZAUR')).toBeInTheDocument();
        expect(screen.getByText('0229')).toBeInTheDocument();
        expect(screen.getByText('3 days left')).toBeInTheDocument();
        expect(screen.getByText('11 days left')).toBeInTheDocument();
        expect(screen.getAllByText('Government bonds')).toHaveLength(1);
    });

    it('shows nothing when no bond can be subscribed, or the list could not be loaded', async () => {
        listOpenOffers.mockResolvedValue([]);
        const { container } = render(<OpenOffersCard />);
        await vi.waitFor(() => {
            expect(listOpenOffers).toHaveBeenCalled();
        });
        expect(container).toBeEmptyDOMElement();

        cleanup();
        listOpenOffers.mockRejectedValue(new Error('down'));
        const failed = render(<OpenOffersCard />);
        await vi.waitFor(() => {
            expect(listOpenOffers).toHaveBeenCalledTimes(2);
        });
        expect(failed.container).toBeEmptyDOMElement();
    });
});
