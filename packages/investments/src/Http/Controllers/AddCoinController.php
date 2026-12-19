<?php

declare(strict_types=1);

namespace Kern\Investments\Http\Controllers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Kern\Investments\Config\InvestmentsConfig;
use Kern\Investments\Enums\Market;
use Kern\Investments\Models\FinancialInstrument;
use Kern\Investments\Parsing\CoinGecko\CoinGeckoAnswers;
use Kern\Investments\Services\CoinGeckoImport;
use RuntimeException;

/**
 * `POST /api/v1/investments/coins` — a coin a search found, added to the market and priced now, so a person
 * can hold it; from then on it is priced with the rest every hour. A coin already here is answered as it
 * is, with no call made. On the lookups budget; and refused once the market keeps as many coins not listed
 * as configured — each is priced every hour, so adding them cannot grow that run without end.
 */
final class AddCoinController
{
    public function __invoke(Request $request, CoinGeckoImport $import, InvestmentsConfig $config): JsonResponse
    {
        ['coin' => $coin] = $request->validate(['coin' => ['required', 'string', 'regex:' . CoinGeckoAnswers::ID]]);
        $known = FinancialInstrument::query()->where('market', Market::COINGECKO)->where('symbol', $coin)->value('id');

        if (is_string($known)) {
            return response()->json(['id' => $known]);
        }

        $unlisted = FinancialInstrument::query()->where('market', Market::COINGECKO)->whereNull('market_rank')->count();

        if ($unlisted >= $config->coingecko->addedMost) {
            throw ValidationException::withMessages(['coin' => 'The market keeps as many coins not among those listed as it may; this one cannot be added.']);
        }

        try {
            return response()->json(['id' => $import->add((string) $coin)], 201);
        } catch (ConnectionException|RuntimeException $failure) {
            return CoinGeckoUnavailable::answer($failure);
        }
    }
}
