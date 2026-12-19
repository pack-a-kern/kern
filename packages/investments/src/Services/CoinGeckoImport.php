<?php

declare(strict_types=1);

namespace Kern\Investments\Services;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Kern\Investments\Config\InvestmentsConfig;
use Kern\Investments\Enums\InstrumentKind;
use Kern\Investments\Enums\InstrumentStatus;
use Kern\Investments\Enums\Market;
use Kern\Investments\Models\FinancialInstrument;
use Kern\Investments\Models\InstrumentPrice;
use Kern\Investments\Parsing\CoinGecko\CoinGeckoAnswers;
use Kern\Investments\Parsing\CoinGecko\CoinQuote;
use Kern\Investments\Parsing\CoinGecko\ListedCoin;
use Kern\Investments\Parsing\ParseFailure;
use Kern\Legislation\Fetching\Exceptions\FetchSizeExceededException;
use Kern\Legislation\Fetching\Exceptions\UnexpectedContentTypeException;
use Kern\Legislation\Fetching\Exceptions\UnexpectedStatusException;

/**
 * Crypto's market, as CoinGecko prices it.
 *
 * - **The listing**, once a day: the coins by market value, as many as configured, each written as an
 *   instrument (kind `CRYPTO`, market `COINGECKO`, symbol CoinGecko's id) with its rank and its figures,
 *   and priced. A coin that leaves the listing keeps its row and its prices — a person may hold it — and
 *   loses its rank.
 * - **The prices**, every hour: each coin known — listed, or added by a person's search — priced again;
 *   and a coin whose past was never read has it read then, so its chart has a past from its first day.
 * - **A coin added** by a person, from a search: written and priced at once, then priced with the rest.
 *
 * A price is kept under the hour CoinGecko stamps it, in UTC — crypto trades every hour of every day, so
 * each hour keeps its own row. Every answer is read whole before anything is written: one that does not
 * read writes nothing (ADR 0025 §6). Each is kept as evidence, and each price names the answer it came from.
 */
final readonly class CoinGeckoImport
{
    private const string MARKETS = 'coins/markets';

    private const string PRICES = 'simple/price';

    private const string CHART = 'coins/%s/market_chart';

    /** Decimals a move is kept to, as CoinGecko's own move is. */
    private const int CHANGE_SCALE = 2;

    public function __construct(
        private InvestmentsConfig $config,
        private CoinGeckoCalls $calls,
        private CoinGeckoAnswers $answers,
        private CoinLogos $logos,
    ) {
    }

    /** @return list<string> a line for the run's output */
    public function listing(): array
    {
        $source = $this->config->coingecko;
        // No more asked for at a time than are listed: fifty listed is one call for fifty, not for 250.
        $size = min($source->listed, $source->pageSize);
        $pages = intdiv($source->listed + $size - 1, $size);
        /** @var list<array{coin: ListedCoin, quote: CoinQuote, evidence: string}> $listed */
        $listed = [];

        for ($page = 1; $page <= $pages; $page++) {
            if ($page > 1) {
                $this->calls->pause();
            }

            $kept = $this->calls->kept(self::MARKETS, [...$this->priced(), 'order' => 'market_cap_desc', 'per_page' => $size, 'page' => $page], 'COINGECKO_MARKETS', "page-{$page}");

            foreach ($this->answers->markets($kept->rawBytes) as $entry) {
                $listed[] = [...$entry, 'evidence' => $kept->sourceDocumentVersionId];
            }
        }

        // A coin that moved between two calls' pages is listed twice: kept once, at its first — higher — place,
        // or one upsert would write the same row twice, which Postgres refuses.
        $unique = [];

        foreach ($listed as $entry) {
            $unique[$entry['coin']->id] ??= $entry;
        }

        $listed = array_slice(array_values($unique), 0, $source->listed);

        $lines = DB::transaction(function () use ($listed): array {
            $now = now();
            $unranked = FinancialInstrument::query()->where('market', Market::COINGECKO)->whereNotNull('market_rank')
                ->whereNotIn('symbol', array_map(static fn (array $entry): string => $entry['coin']->id, $listed))
                ->update(['market_rank' => null, 'updated_at' => $now]);
            $ids = $this->write(array_column($listed, 'coin'), $now);
            $prices = $this->writePrices(array_map(static fn (array $entry): array => [$entry['quote'], $entry['evidence']], $listed), $ids, $now);

            return [sprintf('CoinGecko: %d coins listed, %d priced; %d no longer among them', count($listed), $prices, $unranked)];
        });

        // After the write, outside it: a logo is best-effort, and a slow one holds no transaction open.
        $coins = array_column($listed, 'coin');
        $new = $this->logos->keep($coins);
        $held = count(array_filter($coins, static fn (ListedCoin $coin): bool => CoinLogos::has($coin->id)));

        return [...$lines, sprintf('CoinGecko: %d of %d logos on file, %d of them new', $held, count($coins), $new)];
    }

    /** @return list<string> a line for the run's output */
    public function prices(): array
    {
        $ids = self::idsOf(FinancialInstrument::query()->where('market', Market::COINGECKO)->where('status', InstrumentStatus::ACTIVE)->orderBy('symbol'));
        /** @var list<array{CoinQuote, string}> $quotes */
        $quotes = [];

        foreach (array_chunk(array_map(strval(...), array_keys($ids)), $this->config->coingecko->pageSize) as $index => $chunk) {
            if ($index > 0) {
                $this->calls->pause();
            }

            $kept = $this->calls->kept(self::PRICES, [
                'ids' => implode(',', $chunk),
                'vs_currencies' => strtolower($this->config->coingecko->currency),
                'include_24hr_change' => 'true',
                'include_last_updated_at' => 'true',
                'precision' => 'full',
            ], 'COINGECKO_PRICES', 'chunk-' . ($index + 1));

            foreach ($this->answers->prices($kept->rawBytes, $this->config->coingecko->currency) as $quote) {
                $quotes[] = [$quote, $kept->sourceDocumentVersionId];
            }
        }

        // Coins asked for and none priced is CoinGecko not answering, not a quiet hour: said, not counted as a run.
        if ($ids !== [] && $quotes === []) {
            throw ParseFailure::at('CoinGecko prices', 'no coin asked for was priced');
        }

        $written = DB::transaction(fn (): int => $this->writePrices($quotes, $ids, now()));

        return [sprintf('CoinGecko: %d of %d coins priced', $written, count($ids)), ...$this->history($ids)];
    }

    /**
     * The past prices of the coins never read, as many a run as configured: each over the configured days,
     * one price a day, its latest days one an hour. A call that fails stops the rest until the next hour —
     * CoinGecko refusing one call refuses the next — and the coin it was for stays unread, to be read then.
     *
     * @param array<string, string> $ids instrument id by coin id
     *
     * @return list<string> a line for the run's output; none when every coin's past is read
     */
    private function history(array $ids): array
    {
        $unread = FinancialInstrument::query()->whereIn('id', array_values($ids))->whereNull('history_read_at');
        $total = (clone $unread)->count();
        $read = 0;

        if ($total === 0) {
            return [];
        }

        foreach ($unread->orderBy('symbol')->limit($this->config->coingecko->historyPerRun)->get(['id', 'symbol']) as $instrument) {
            try {
                $this->readHistory($instrument->id, (string) $instrument->symbol);
            } catch (ParseFailure|ConnectionException|UnexpectedStatusException|UnexpectedContentTypeException|FetchSizeExceededException $failure) {
                // What failed, by its kind alone: a failure's message carries the address it was asked at.
                return [sprintf('CoinGecko: the past of %d of %d coins read; stopped at %s (%s), the rest next hour', $read, $total, $instrument->symbol, class_basename($failure))];
            }

            $read++;
        }

        return [$read === $total ? sprintf('CoinGecko: the past of %d coins read', $read) : sprintf('CoinGecko: the past of %d of %d coins read; the rest next hour', $read, $total)];
    }

    /**
     * One coin's past: both answers read before anything is written. A price already kept for an hour — the
     * hourly run's own, to the minute — stays; the past only fills the hours before. Each price's move is
     * over the day before it, worked out from the price a day earlier when there is one.
     */
    private function readHistory(string $instrumentId, string $coin): void
    {
        $source = $this->config->coingecko;
        $read = [];

        // The hourly answer first: where both price an hour, its price is the nearer one.
        foreach ([$source->hourlyHistoryDays, $source->historyDays] as $days) {
            $this->calls->pause();
            $kept = $this->calls->kept(sprintf(self::CHART, rawurlencode($coin)), [...$this->priced(), 'days' => $days], 'COINGECKO_HISTORY', "history-{$coin}-{$days}d");

            foreach ($this->answers->chart($kept->rawBytes, $coin) as $quote) {
                $read[self::hourOf($quote->pricedAt)] ??= [$quote, $kept->sourceDocumentVersionId];
            }
        }

        $now = now();
        $rows = [];

        foreach ($read as [$quote, $evidence]) {
            $before = $read[self::hourOf($quote->pricedAt->modify('-1 day'))][0] ?? null;
            $change = $before === null ? null : bcdiv(bcmul(bcsub($quote->price, $before->price, CoinGeckoAnswers::PLACES), '100', CoinGeckoAnswers::PLACES), $before->price, self::CHANGE_SCALE);
            $rows[] = self::row($instrumentId, new CoinQuote($coin, $quote->price, $change, $quote->pricedAt), $evidence, $now);
        }

        DB::transaction(function () use ($rows, $instrumentId, $now): void {
            foreach (array_chunk($rows, $this->config->writeChunk) as $chunk) {
                DB::table('ext_instrument_prices')->insertOrIgnore($chunk);
            }

            FinancialInstrument::query()->whereKey($instrumentId)->update(['history_read_at' => $now, 'updated_at' => $now]);
        });
    }

    /** The hour a price is kept under, in UTC. */
    private static function hourOf(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H');
    }

    /** @return array<string, mixed> a price's row, under its hour in UTC */
    private static function row(string $instrumentId, CoinQuote $quote, string $evidence, Carbon $now): array
    {
        $at = $quote->pricedAt->setTimezone(new DateTimeZone('UTC'));

        return [
            'id' => (string) Str::uuid7(),
            'instrument_id' => $instrumentId,
            'trading_date' => $at->format('Y-m-d'),
            'trading_hour' => (int) $at->format('G'),
            'price' => $quote->price,
            'change_percent' => $quote->changePercent,
            'priced_at' => $quote->pricedAt,
            'evidence_id' => $evidence,
            'created_at' => $now,
            'updated_at' => $now,
        ];
    }

    /** A coin a person found, written and priced; its instrument's id. */
    public function add(string $coinId): string
    {
        $kept = $this->calls->kept(self::MARKETS, [...$this->priced(), 'ids' => $coinId], 'COINGECKO_MARKETS', "coin-{$coinId}");
        $entry = array_values(array_filter($this->answers->markets($kept->rawBytes), static fn (array $entry): bool => $entry['coin']->id === $coinId))[0]
            ?? throw ParseFailure::at('CoinGecko markets', 'the coin asked for is not priced');

        $id = DB::transaction(function () use ($entry, $kept, $coinId): string {
            $now = now();
            $ids = $this->write([$entry['coin']], $now);
            $this->writePrices([[$entry['quote'], $kept->sourceDocumentVersionId]], $ids, $now);

            return $ids[$coinId];
        });
        $this->logos->keep([$entry['coin']]);

        return $id;
    }

    /** @return array<string, string> what every call that prices asks for: the configured currency */
    private function priced(): array
    {
        return ['vs_currency' => strtolower($this->config->coingecko->currency)];
    }

    /**
     * @param list<ListedCoin> $coins
     *
     * @return array<string, string> instrument id by coin id
     */
    private function write(array $coins, Carbon $now): array
    {
        foreach (array_chunk($coins, $this->config->writeChunk) as $chunk) {
            FinancialInstrument::query()->upsert(array_map(fn (ListedCoin $coin): array => [
                'id' => (string) Str::uuid7(),
                'kind' => InstrumentKind::CRYPTO->value,
                'symbol' => $coin->id,
                'ticker' => $coin->ticker,
                'name' => $coin->name,
                // A coin has no issuer: its own name stands where a share's company would.
                'issuer_name' => $coin->name,
                'currency' => $this->config->coingecko->currency,
                'market' => Market::COINGECKO->value,
                'market_rank' => $coin->rank,
                'coin_figures' => $coin->figures === null ? null : json_encode($coin->figures->toStored(), JSON_THROW_ON_ERROR),
                'status' => InstrumentStatus::ACTIVE->value,
                'listing_read_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ], $chunk), ['market', 'symbol'], ['ticker', 'name', 'issuer_name', 'market_rank', 'coin_figures', 'status', 'listing_read_at', 'updated_at']);
        }

        return self::idsOf(FinancialInstrument::query()->where('market', Market::COINGECKO)
            ->whereIn('symbol', array_map(static fn (ListedCoin $coin): string => $coin->id, $coins)));
    }

    /**
     * @param Builder<FinancialInstrument> $query
     *
     * @return array<string, string> instrument id by coin id
     */
    private static function idsOf(Builder $query): array
    {
        $ids = [];

        foreach ($query->get(['id', 'symbol']) as $instrument) {
            if ($instrument->symbol !== null) {
                $ids[$instrument->symbol] = $instrument->id;
            }
        }

        return $ids;
    }

    /**
     * @param list<array{CoinQuote, string}> $quotes each with the answer it was read from
     * @param array<string, string> $ids instrument id by coin id
     */
    private function writePrices(array $quotes, array $ids, Carbon $now): int
    {
        $rows = [];

        foreach ($quotes as [$quote, $evidence]) {
            if (! isset($ids[$quote->id])) {
                continue;
            }

            // One row an hour, in UTC: a second reading within the hour replaces the first.
            $rows[$ids[$quote->id] . self::hourOf($quote->pricedAt)] = self::row($ids[$quote->id], $quote, $evidence, $now);
        }

        foreach (array_chunk(array_values($rows), $this->config->writeChunk) as $chunk) {
            DB::table('ext_instrument_prices')->upsert($chunk, InstrumentPrice::KEY, InstrumentPrice::REFRESHED);
        }

        return count($rows);
    }
}
