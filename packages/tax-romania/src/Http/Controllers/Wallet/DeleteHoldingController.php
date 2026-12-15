<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Http\Controllers\Wallet;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Kern\TaxRomania\Wallet\Actions\DeleteHolding;
use Kern\TaxRomania\Wallet\Exceptions\HoldingRefusedException;

/**
 * `DELETE /api/v1/subjects/{subject}/wallet/holdings/{lot}` — a purchase taken back, with its payment and the
 * payouts credited to it. Thin over `DeleteHolding`, which refuses one a sale was computed from.
 */
final class DeleteHoldingController
{
    public function __invoke(Request $request, string $subject, string $lot, DeleteHolding $delete): JsonResponse|Response
    {
        $id = $request->user()?->getAuthIdentifier();

        try {
            $delete($lot, is_scalar($id) ? (string) $id : null);
        } catch (HoldingRefusedException $exception) {
            return response()->json(['message' => $exception->getMessage(), 'reason' => $exception->reason->value], 422);
        }

        return response()->noContent();
    }
}
