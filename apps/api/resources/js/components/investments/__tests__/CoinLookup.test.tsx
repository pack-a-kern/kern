import { cleanup, fireEvent, render, screen } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import type { CoinSearch } from '../../../types/investments';
import { CoinLookup } from '../CoinLookup';

const searchCoins = vi.fn<(words: string) => Promise<CoinSearch>>();
const addCoin = vi.fn<(coin: string) => Promise<string>>();
const visit = vi.fn();

vi.mock('../../../api/investmentsApi', () => ({
    searchCoins: (words: string) => searchCoins(words),
    addCoin: (coin: string) => addCoin(coin),
}));

vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, className }: { href: string; children: ReactNode; className?: string }) => (
        <a href={href} className={className}>
            {children}
        </a>
    ),
    router: {
        visit: (href: string) => {
            visit(href);
        },
    },
}));

afterEach(() => {
    cleanup();
    searchCoins.mockReset();
    addCoin.mockReset();
    visit.mockReset();
});

const found: CoinSearch = {
    coingeckoUrl: 'https://www.coingecko.com',
    coins: [
        { coin: 'alpha-coin', ticker: 'ALC', name: 'Alpha Coin', rank: 1500, instrumentId: 'id-alpha' },
        { coin: 'beta-coin', ticker: 'BTC2', name: 'Beta Coin', rank: null, instrumentId: null },
    ],
};

function find(query: string): void {
    render(<CoinLookup query={query} />);
    fireEvent.click(screen.getByRole('button', { name: `Search CoinGecko for “${query}”` }));
}

describe('CoinLookup', () => {
    it('asks CoinGecko only when told to, never for the words alone', () => {
        render(<CoinLookup query="beta" />);

        expect(searchCoins).not.toHaveBeenCalled();
        expect(screen.getByRole('button', { name: 'Search CoinGecko for “beta”' })).toBeEnabled();
    });

    it('offers to open a coin already on the market and to add one that is not, crediting CoinGecko', async () => {
        searchCoins.mockResolvedValue(found);

        find('coin');

        expect(await screen.findByText('Alpha Coin')).toBeInTheDocument();
        expect(searchCoins).toHaveBeenCalledWith('coin');
        expect(screen.getByRole('link', { name: 'Open' })).toHaveAttribute('href', '/investments/id-alpha');
        expect(screen.getByText('#1500 by market value', { exact: false })).toBeInTheDocument();
        const credit = screen.getByRole('link', { name: 'Data provided by CoinGecko' });
        expect(credit).toHaveAttribute('href', 'https://www.coingecko.com');
        expect(credit).toHaveAttribute('rel', 'noopener noreferrer');
    });

    it('adds a coin and opens it', async () => {
        searchCoins.mockResolvedValue(found);
        addCoin.mockResolvedValue('id-beta');
        find('beta');

        fireEvent.click(await screen.findByRole('button', { name: 'Add' }));

        await vi.waitFor(() => {
            expect(visit).toHaveBeenCalledWith('/investments/id-beta');
        });
        expect(addCoin).toHaveBeenCalledWith('beta-coin');
    });

    it('says when CoinGecko found nothing', async () => {
        searchCoins.mockResolvedValue({ coingeckoUrl: 'https://www.coingecko.com', coins: [] });

        find('nothing');

        expect(await screen.findByText('CoinGecko found no coin by that name.')).toBeInTheDocument();
    });
});
