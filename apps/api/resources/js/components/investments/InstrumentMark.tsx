import { useState, type JSX } from 'react';

/**
 * An instrument's mark beside its name: its logo when the app keeps one — a coin's from CoinGecko, an
 * issuer's from its BVB page — otherwise a small tile of its code's first two letters. The logo loads lazily
 * and falls back to the letters if the image fails, so a row never shows a broken image.
 */
export function InstrumentMark({ logoUrl, code }: { logoUrl: string | null; code: string }): JSX.Element {
    const [failed, setFailed] = useState(false);
    const initials =
        code
            .replace(/[^A-Za-z0-9]/g, '')
            .slice(0, 2)
            .toUpperCase() || '—';

    if (logoUrl !== null && !failed) {
        return (
            <span className="market-issuer-mark">
                <img
                    src={logoUrl}
                    alt=""
                    loading="lazy"
                    decoding="async"
                    onError={() => {
                        setFailed(true);
                    }}
                />
            </span>
        );
    }

    return (
        <span className="market-issuer-mark market-issuer-mark-fallback" aria-hidden="true">
            {initials}
        </span>
    );
}
