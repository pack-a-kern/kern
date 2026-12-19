import { apiRequest } from '../lib/http';
import {
    type HeldAt,
    type HoldingPage,
    type Instrument,
    type InstrumentDetail,
    type InstrumentKind,
    type InstrumentPage,
    type IssuerProfile,
    type InstrumentStatus,
    type PayoutRow,
    type PricePoint,
    type Programme,
    type CoinSearch,
    parseCoinSearch,
    parseHoldingPage,
    parseInstrument,
    parseInstrumentDetail,
    parseInstrumentPage,
    parseIssuerProfile,
    parsePayoutRow,
    parsePricePoint,
} from '../types/investments';
import { obj, str } from '../lib/json';

/** One page of the market: active by default, filtered and searched as asked, with what the filters keep. */
export async function listInstruments(filters: {
    kind?: InstrumentKind;
    status?: InstrumentStatus;
    programme?: Programme;
    q?: string;
    page?: number;
    perPage?: number;
}): Promise<InstrumentPage> {
    const { perPage, ...rest } = filters;
    const query = new URLSearchParams();

    for (const [key, value] of Object.entries({ ...rest, per_page: perPage })) {
        if ((typeof value === 'string' && value !== '') || typeof value === 'number') {
            query.set(key, String(value));
        }
    }

    const suffix = query.size === 0 ? '' : `?${query.toString()}`;

    return parseInstrumentPage(JSON.parse(await apiRequest(`/v1/investments/instruments${suffix}`)));
}

/** The coins CoinGecko finds for the words, for one not on the market yet. Reaches out: on its own budget. */
export async function searchCoins(words: string): Promise<CoinSearch> {
    return parseCoinSearch(
        JSON.parse(await apiRequest(`/v1/investments/coins/search?${new URLSearchParams({ q: words }).toString()}`)),
    );
}

/** Adds a coin a search found to the market, priced now; the instrument it is. */
export async function addCoin(coin: string): Promise<string> {
    return str(obj(JSON.parse(await apiRequest('/v1/investments/coins', { method: 'POST', body: { coin } }))), 'id');
}

/** The government bonds that can be subscribed today — by currency, then the highest rate first. */
export async function listOpenOffers(): Promise<Instrument[]> {
    const body = obj(JSON.parse(await apiRequest('/v1/investments/offers')));

    return (Array.isArray(body.data) ? body.data : []).map(parseInstrument);
}

export async function getInstrument(id: string): Promise<InstrumentDetail> {
    return parseInstrumentDetail(JSON.parse(await apiRequest(`/v1/investments/instruments/${encodeURIComponent(id)}`)));
}

/** The payments an instrument's list shows, in date order — asked for when the list is opened. */
export async function listInstrumentPayouts(id: string): Promise<PayoutRow[]> {
    const answer = obj(JSON.parse(await apiRequest(`/v1/investments/instruments/${encodeURIComponent(id)}/payouts`)));

    return (Array.isArray(answer.data) ? answer.data : []).map(parsePayoutRow);
}

/** A listed instrument's profile as last read from BVB, by its symbol — or null when it has never been read. Never reaches out. */
export async function getIssuerProfile(symbol: string): Promise<IssuerProfile | null> {
    const answer: unknown = JSON.parse(await apiRequest(`/v1/investments/issuers/${encodeURIComponent(symbol)}`));

    return answer === null ? null : parseIssuerProfile(answer);
}

/** Reads the company's profile from BVB now — the stored one while it is still fresh. */
export async function refreshIssuerProfile(symbol: string): Promise<IssuerProfile> {
    return parseIssuerProfile(
        JSON.parse(
            await apiRequest(`/v1/investments/issuers/${encodeURIComponent(symbol)}/refresh`, { method: 'POST' }),
        ),
    );
}

/** The price each trading day from `from` to `to`, oldest first. */
/** The price on each trading day of the last so many months, oldest first — the server counts the span. */
/** Each day's close over so many months, or every price kept — a coin's each hour — over so many days. */
export async function getPrices(id: string, span: { months: number } | { days: number }): Promise<PricePoint[]> {
    const query = 'days' in span ? { days: String(span.days) } : { months: String(span.months) };
    const answer = obj(
        JSON.parse(
            await apiRequest(
                `/v1/investments/instruments/${encodeURIComponent(id)}/prices?${new URLSearchParams(query).toString()}`,
            ),
        ),
    );

    return (Array.isArray(answer.data) ? answer.data : []).map(parsePricePoint);
}

const holdingsPath = (subjectId: string): string => `/v1/subjects/${encodeURIComponent(subjectId)}/wallet/holdings`;

/** One page of positions still held (`open`) or sold, each with its purchases, as the server computes them. */
export async function listHoldings(
    subjectId: string,
    state: 'open' | 'sold',
    page: number,
    perPage: number,
): Promise<HoldingPage> {
    const query = new URLSearchParams({ state, page: String(page), per_page: String(perPage) });

    return parseHoldingPage(JSON.parse(await apiRequest(`${holdingsPath(subjectId)}?${query.toString()}`)));
}

/** A purchase: the instrument's terms are its own, the rest is what was paid. The server finds or opens the money account for where it is held. */
export async function addHolding(
    subjectId: string,
    holding: {
        instrumentId: string;
        units: string;
        pricePerUnit: string;
        boughtOn: string;
        feesMinor: number;
        heldAt: HeldAt;
        /** The account whose money paid for it, or null when it was bought from an untracked account. */
        fundingAccountId?: string | null;
    },
): Promise<void> {
    await apiRequest(holdingsPath(subjectId), {
        method: 'POST',
        body: {
            instrument_id: holding.instrumentId,
            units: holding.units,
            price_per_unit: holding.pricePerUnit,
            bought_on: holding.boughtOn,
            fees_minor: holding.feesMinor,
            held_at: holding.heldAt,
            ...(holding.fundingAccountId ? { funding_account_id: holding.fundingAccountId } : {}),
        },
    });
}

/**
 * A purchase corrected: its units, price, date and fees. The server refuses one something was already
 * computed from, and moves the money that paid for it with it.
 */
export async function editHolding(
    subjectId: string,
    lotId: string,
    purchase: { units: string; pricePerUnit: string; boughtOn: string; feesMinor: number },
): Promise<void> {
    await apiRequest(`${holdingsPath(subjectId)}/${encodeURIComponent(lotId)}`, {
        method: 'PATCH',
        body: {
            units: purchase.units,
            price_per_unit: purchase.pricePerUnit,
            bought_on: purchase.boughtOn,
            fees_minor: purchase.feesMinor,
        },
    });
}

/**
 * A purchase taken back, with its payment and the payouts credited to it — to add again at the right place or
 * of the right instrument. The server refuses one a sale was computed from.
 */
export async function deleteHolding(subjectId: string, lotId: string): Promise<void> {
    await apiRequest(`${holdingsPath(subjectId)}/${encodeURIComponent(lotId)}`, { method: 'DELETE' });
}

/** Units sold early, first in, first out: the server computes the proceeds, the gain and what was withheld. */
export async function sellHolding(
    subjectId: string,
    sale: {
        accountId: string;
        instrumentId: string;
        units: string;
        pricePerUnit: string;
        soldOn: string;
        feesMinor: number;
    },
): Promise<void> {
    await apiRequest(`${holdingsPath(subjectId)}/sales`, {
        method: 'POST',
        body: {
            account_id: sale.accountId,
            instrument_id: sale.instrumentId,
            units: sale.units,
            price_per_unit: sale.pricePerUnit,
            sold_on: sale.soldOn,
            fees_minor: sale.feesMinor,
        },
    });
}
