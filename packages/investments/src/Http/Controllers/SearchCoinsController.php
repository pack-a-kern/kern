<?php

declare(strict_types=1);

namespace Kern\Investments\Http\Controllers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Kern\Investments\Config\InvestmentsConfig;
use Kern\Investments\Enums\Market;
use Kern\Investments\Models\FinancialInstrument;
use Kern\Investments\Parsing\CoinGecko\CoinGeckoAnswers;
use Kern\Investments\Parsing\CoinGecko\ListedCoin;
use Kern\Investments\Services\CoinGeckoCalls;
use RuntimeException;

/**
 * `GET /api/v1/investments/coins/search?q=` — the coins CoinGecko finds for a person's words, for one not
 * among those listed: each with the instrument it already is here, if it is one. On the lookups budget,
 * since it reaches out; nothing found is kept, a search prices nothing. CoinGecko's answer to the same
 * words is kept a while, so the same search asked again spends none of CoinGecko's budget.
 */
final class SearchCoinsController
{
    public function __invoke(Request $request, CoinGeckoCalls $calls, CoinGeckoAnswers $answers, InvestmentsConfig $config): JsonResponse
    {
        ['q' => $words] = $request->validate(['q' => ['required', 'string', 'min:2', 'max:64']]);

        try {
            $words = trim((string) $words);
            $ask = static fn (): string => $calls->read('search', ['query' => $words]);
            $seconds = $config->coingecko->searchCacheSeconds;
            $answer = $seconds === 0 ? $ask() : Cache::remember('investments:coingecko:search:' . hash('sha256', mb_strtolower($words)), $seconds, $ask);
            $found = $answers->search($answer, $config->coingecko->searchResults);
        } catch (ConnectionException|RuntimeException $failure) {
            return CoinGeckoUnavailable::answer($failure);
        }

        $known = FinancialInstrument::query()->where('market', Market::COINGECKO)
            ->whereIn('symbol', array_map(static fn (ListedCoin $coin): string => $coin->id, $found))
            ->pluck('id', 'symbol')->all();

        return response()->json(['coingeckoUrl' => $config->coingecko->siteUrl, 'data' => array_map(static fn (ListedCoin $coin): array => [
            'coin' => $coin->id,
            'ticker' => $coin->ticker,
            'name' => $coin->name,
            'rank' => $coin->rank,
            'instrumentId' => $known[$coin->id] ?? null,
        ], $found)]);
    }
}
