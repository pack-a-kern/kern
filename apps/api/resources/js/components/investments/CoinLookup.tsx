import { Link, router } from '@inertiajs/react';
import { Plus, Search } from 'lucide-react';
import { useState, type JSX } from 'react';

import { addCoin, searchCoins } from '../../api/investmentsApi';
import { useTranslation } from '../../i18n';
import { describeApiFailure } from '../../lib/apiErrors';
import type { CoinSearch } from '../../types/investments';
import { PanelButton } from '../panel';
import { CoinGeckoCredit } from './CoinGeckoCredit';

/**
 * The market's own search carried on to CoinGecko, under the list it filters: a coin not among those
 * listed, asked for when the reader presses — never as the words are typed, each search being a call on
 * CoinGecko's budget and the person's — and added to the market from the answer, which opens it. A coin
 * already here is opened instead. Keyed by the search by its caller, so new words start it again.
 */
export function CoinLookup({ query }: { query: string }): JSX.Element {
    const { t } = useTranslation();
    const words = t((d) => d.pages.market.coingecko);
    const [found, setFound] = useState<CoinSearch | null>(null);
    const [busy, setBusy] = useState<string | null>(null);
    const [problem, setProblem] = useState<string | null>(null);

    const find = (): void => {
        setBusy('search');
        setProblem(null);
        searchCoins(query)
            .then(setFound)
            .catch((cause: unknown) => {
                setProblem(describeApiFailure(cause, t));
            })
            .finally(() => {
                setBusy(null);
            });
    };

    const add = (coin: string): void => {
        setBusy(coin);
        setProblem(null);
        addCoin(coin)
            .then((id) => {
                router.visit(`/investments/${id}`);
            })
            .catch((cause: unknown) => {
                setProblem(`${words.addFailed} ${describeApiFailure(cause, t)}`);
                setBusy(null);
            });
    };

    return (
        <div className="space-y-2 border-t px-4 py-3">
            {found === null ? (
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <p className="note">{words.prompt}</p>
                    <PanelButton inline disabled={busy !== null} onClick={find}>
                        <Search className="size-3.5" aria-hidden="true" />
                        {words.find.replace('{query}', query)}
                    </PanelButton>
                </div>
            ) : found.coins.length === 0 ? (
                <p className="note">{words.none}</p>
            ) : (
                <ul className="divide-y">
                    {found.coins.map((coin) => (
                        <li key={coin.coin} className="flex items-center justify-between gap-3 py-2">
                            <div className="min-w-0">
                                <div className="truncate font-semibold">{coin.name}</div>
                                <div className="note">
                                    <span className="mono">{coin.ticker}</span>
                                    {coin.rank === null
                                        ? null
                                        : ` · ${t((d) => d.pages.market.rank).replace('{rank}', String(coin.rank))}`}
                                </div>
                            </div>
                            {coin.instrumentId === null ? (
                                <PanelButton
                                    inline
                                    disabled={busy !== null}
                                    onClick={() => {
                                        add(coin.coin);
                                    }}
                                >
                                    <Plus className="size-3.5" aria-hidden="true" />
                                    {words.add}
                                </PanelButton>
                            ) : (
                                <Link href={`/investments/${coin.instrumentId}`} className="text-info">
                                    {words.open}
                                </Link>
                            )}
                        </li>
                    ))}
                </ul>
            )}
            {problem === null ? null : (
                <p className="note text-destructive" role="alert">
                    {problem}
                </p>
            )}
            {found === null ? null : <CoinGeckoCredit url={found.coingeckoUrl} />}
        </div>
    );
}
