<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Http\Controllers\Wallet;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Kern\TaxRomania\Wallet\Actions\EditHolding;
use Kern\TaxRomania\Wallet\DataTransferObjects\EditHoldingInput;
use Kern\TaxRomania\Wallet\Exceptions\HoldingRefusedException;
use Kern\TaxRomania\Wallet\Models\InvestmentLot;

/**
 * `PATCH /api/v1/subjects/{subject}/wallet/holdings/{lot}` — a purchase corrected: its units, price per
 * unit, date or fees, each `sometimes`, an absent one unchanged. The instrument, the place it is held, the
 * account that paid and the broker's reference are refused outright rather than ignored: they are what the
 * purchase is, and a caller must not believe it changed one. Thin over `EditHolding`, which refuses a
 * purchase something was already computed from.
 */
final class UpdateHoldingController
{
    public function __invoke(Request $request, string $subject, string $lot, EditHolding $edit): JsonResponse
    {
        $validated = $request->validate([
            'instrument_id' => ['prohibited'],
            'held_at' => ['prohibited'],
            'funding_account_id' => ['prohibited'],
            'external_ref' => ['prohibited'],
            'units' => ['sometimes', 'string', 'regex:' . InvestmentLot::DECIMAL],
            'price_per_unit' => ['sometimes', 'string', 'regex:' . InvestmentLot::DECIMAL],
            'bought_on' => ['sometimes', 'date_format:Y-m-d', 'before_or_equal:today'],
            'fees_minor' => ['sometimes', 'integer', 'min:0'],
        ]);

        $id = $request->user()?->getAuthIdentifier();

        try {
            $edited = $edit(new EditHoldingInput(
                lotId: $lot,
                units: array_key_exists('units', $validated) ? AddHoldingController::decimal($validated, 'units') : null,
                pricePerUnit: array_key_exists('price_per_unit', $validated) ? AddHoldingController::decimal($validated, 'price_per_unit') : null,
                boughtOn: array_key_exists('bought_on', $validated) ? DepositFields::str($validated, 'bought_on') : null,
                feesMinor: array_key_exists('fees_minor', $validated) ? DepositFields::int($validated, 'fees_minor') : null,
                actorId: is_scalar($id) ? (string) $id : null,
            ));
        } catch (HoldingRefusedException $exception) {
            return response()->json(['message' => $exception->getMessage(), 'reason' => $exception->reason->value], 422);
        }

        return response()->json(['id' => $edited->id]);
    }
}
