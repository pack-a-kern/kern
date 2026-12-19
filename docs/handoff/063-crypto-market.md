# 063 — Crypto on the market, held like a share

**Milestone:** (outside the milestones) **Status:** built.
**Date:** 2026-12-18

## Why

A coin was a `CRYPTO` *account*: a stream of typed transactions, with no price and no gain worked out.
It is now an *instrument* on the market, like a share. A person holds it as a lot, it is valued at its
latest price, and its sale is filed as a crypto gain for the tax rule that was already waiting for one
(`CryptoGainIncomeTaxRule`).

## The source

CoinGecko's public API (`config/sources.php`: `COINGECKO`, tier D, host `api.coingecko.com` only).
Prices are in USD (`INVESTMENTS_COINGECKO_CURRENCY`). A holding of a coin is bought and sold in USD, and
its gain is converted to RON at BNR's rate, like any foreign-currency holding's.

- **The Demo key is optional** (`INVESTMENTS_COINGECKO_DEMO_KEY`, CoinGecko's free one).
  - Without it, the API answers on a budget shared by every caller from the server's address, about
    5 calls a minute. `INVESTMENTS_COINGECKO_SPACING_SECONDS` (15) keeps one run under it.
  - With it, the limit is 100 calls a minute and 10,000 a month. Listing the top 50 coins daily
    (`INVESTMENTS_COINGECKO_LISTED=50`, one call) and pricing them hourly takes about 750 calls a month.
  - The key goes out as a request header (`CoinGeckoSource::headers()`), never in an address. An address
    is stored with what it fetched. `AllowlistedHttpFetcher::fetch` takes a caller's headers for this.
    They never replace the source's User-Agent.
- **Attribution.** "Data provided by CoinGecko", linked, sits wherever a coin's price is shown: the
  market list, the coin's page, and a search's answer.

## What runs

| Task | Command | When | What |
|---|---|---|---|
| `investments.import_coingecko_listing` | `kern:investments:import-coingecko-listing` | daily | `/coins/markets`, `listed` coins `page_size` to a call. Each is upserted (kind `CRYPTO`, market `COINGECKO`, symbol = CoinGecko id, `ticker`, `market_rank`, `coin_figures`) and priced. A coin that leaves the listing keeps its row and prices and loses its rank. Each coin's logo is then fetched once from `coin-images.coingecko.com` (PNG, JPEG or WebP; never SVG) onto the `issuer_logos` disk under `coins/{id}`, and served by `GET /api/v1/investments/coins/{coin}/logo`. |
| `investments.import_coingecko_prices` | `kern:investments:import-coingecko-prices` | hourly | `/simple/price` for every active coin, `page_size` ids to a call. Each hour keeps its own row: `ext_instrument_prices.trading_hour` (0–23, UTC), part of the unique key with the instrument and day; a once-a-day price (BVB) keeps hour 0. The chart offers 24 hours and 7 days by the hour (`?days=`), months by each day's close (`?months=`). |

**A coin's past.** The hourly run also reads the past of each coin it finds with
`ext_financial_instruments.history_read_at` empty (the column BVB's chart import already sets), so a
coin's chart has a past from its first run. No separate task.

- Two calls a coin to `/coins/{id}/market_chart`: `INVESTMENTS_COINGECKO_HOURLY_HISTORY_DAYS` (7, 2–90:
  CoinGecko answers that span by the hour) and `INVESTMENTS_COINGECKO_HISTORY_DAYS` (365, 1–365: by the
  day; the free plans go back a year). Where both price an hour, the hourly one is kept.
- An hour already priced keeps its price (`insertOrIgnore`). A past price's move is worked out from the
  price 24 hours before it, when there is one.
- At most `INVESTMENTS_COINGECKO_HISTORY_PER_RUN` (20) coins a run. At 15 seconds a call that is about
  ten minutes, well inside a long task's 30-minute limit. The rest are read in the next hours.
- A call that fails (a refusal, a timeout, an answer that does not read) stops the rest for that run. The
  coin stays unread and is tried again the next hour. The prices already written stay. The run's output
  says how many coins were read and where it stopped.
- A coin added by a search, or new to the listing, has its past read the next hour.

Every answer that prices is kept as evidence (`ext_source_document_versions`), and each price names it.
An answer that does not read writes nothing. One coin in it that does not read is left out, and the
others are still written.

## A coin's page

`ext_financial_instruments.coin_figures` (JSON, null for every other kind) keeps what the daily listing
gives beside the price: market cap, 24h volume, 24h low and high, circulating and maximum supply, and the
all-time high with its day (`CoinFigures`). The coin's page shows them as tiles. The server works out
how far the latest hourly price is from the all-time high and how much of the maximum supply is out.

## A coin not listed

On the market page, a search on the Crypto tab — or one that found nothing on All — offers, under the
list, to carry the same words to CoinGecko. It asks only when pressed.

`GET /api/v1/investments/coins/search?q=` asks CoinGecko's `/search`. The answer is not kept.
`POST /api/v1/investments/coins {coin}` adds the coin found and prices it at once. From then on it is
priced every hour with the rest. Both endpoints:

- run on `investments-lookups-per-user`: each person's budget (`INVESTMENTS_API_LOOKUPS_*`), and
  everyone's together (`INVESTMENTS_API_LOOKUPS_OVERALL_*`, 200 an hour). CoinGecko's budget is the
  server's, shared with the hourly import, so a few people searching cannot spend it;
- answer 503 `COINGECKO_UNAVAILABLE` when CoinGecko fails, without repeating the words searched.

A search's answer is kept in the cache for the same words (case and spaces aside) for
`INVESTMENTS_COINGECKO_SEARCH_CACHE_SECONDS` (600), so asking again makes no call.

Adding a coin already on the market makes no call. A new one is refused (422 on `coin`) once the
market keeps `INVESTMENTS_COINGECKO_ADDED_MOST` (200) coins not in the listing — added ones, and
ones that fell out of it. Each is priced every hour, so adding cannot grow that run without end.

The Demo key goes only to the host first asked. `AllowlistedHttpFetcher` sends a caller's headers on
no hop past a redirect to another host, even an allowed one such as the image server.

## Holding one

- **Precision.** Units and prices per unit take 10 decimal places (`InvestmentLot::PLACES`): a satoshi
  is 0.00000001. Positions show units without padding zeros. An average price under 1 is shown to the
  places it needs (`LotAmounts::perUnit`).
- **Valuation.** A coin is valued per unit, as a share is (`InstrumentKind::isPricedPerUnit`). A
  position carries the market price it is valued at (`marketPrice`) and its logo (`logoUrl`, shared with
  the market through `InstrumentLogo`). The holdings row shows both, with the result on a green or red pill.
- **Selling.** No tax is withheld (`HoldingIncome::isWithheldAtSource`). The **whole proceeds**, net
  of the sale's fees, are filed as `CRYPTO_GAIN`, and what the coins cost is left out
  (`HoldingIncome::isTaxedOnProceeds`). This was decided on 2026-12-18: the cost of coins bought
  elsewhere can't be matched to the money a sale brings in, so every amount a coin turns into money is
  taxed whole. The law taxes the gain, so this never owes less than the gain would; it can owe more.
  Nothing is ever negative, so a crypto loss never touches CASS or any other income. A security's sale
  is unchanged: the gain beside the cost, and a loss not carried.
- **Accounts.** A `CRYPTO` account can no longer be opened (server and form). Existing ones are still
  listed, filtered and edited.

## Open

- The small-gain exemptions the crypto rule notes are still not approved parameters.
