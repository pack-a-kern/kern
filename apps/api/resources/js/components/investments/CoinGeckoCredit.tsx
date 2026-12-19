import type { JSX } from 'react';

import { useTranslation } from '../../i18n';

/**
 * The credit CoinGecko's free API asks for wherever its data is shown: its name, linked to its site —
 * opened in a new tab, since it leaves the app.
 */
export function CoinGeckoCredit({ url }: { url: string }): JSX.Element {
    const { t } = useTranslation();

    return (
        <a href={url} target="_blank" rel="noopener noreferrer" className="note text-info">
            {t((d) => d.pages.market.coingecko.attribution)}
        </a>
    );
}
