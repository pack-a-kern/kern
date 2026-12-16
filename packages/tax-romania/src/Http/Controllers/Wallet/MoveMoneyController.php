<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Http\Controllers\Wallet;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Kern\Platform\Tenancy\TenantContext;
use Kern\TaxRomania\Rules\StreamSource;
use Kern\TaxRomania\Wallet\Actions\MoveMoney;
use Kern\TaxRomania\Wallet\Enums\AccountKind;
use Kern\TaxRomania\Wallet\Exceptions\MoveExceedsBalanceException;
use Kern\TaxRomania\Wallet\Exceptions\MoveNotPossibleException;
use Kern\TaxRomania\Wallet\Models\FinancialAccount;

/**
 * `POST wallet/transactions/moves` — money taken out of an investments account into another of the
 * taxpayer's own; see {@see MoveMoney}.
 *
 * What can be told from the request alone is refused here as a field error: an account that is not this
 * taxpayer's or not of the right kind, the same account twice, a currency the destination does not take,
 * a day still to come. What depends on the ledger — the balance — is the action's, answered 409 with its
 * reason.
 */
final class MoveMoneyController
{
    public function __invoke(Request $request, TenantContext $tenant, MoveMoney $move): JsonResponse
    {
        $validated = $request->validate([
            'from_account_id' => ['bail', 'required', 'uuid', static function (string $attribute, mixed $value, Closure $fail): void {
                $account = FinancialAccount::query()->find(is_string($value) ? $value : '');

                if ($account === null || $account->kind !== AccountKind::INVESTMENTS) {
                    $fail(__('tax-romania::wallet.move_from_investments'));
                }
            }],
            'to_account_id' => ['bail', 'required', 'uuid', 'different:from_account_id', new StreamSource(), static function (string $attribute, mixed $value, Closure $fail) use ($request): void {
                $to = FinancialAccount::query()->find(is_string($value) ? $value : '');
                $fromId = $request->input('from_account_id');
                $from = is_string($fromId) && Str::isUuid($fromId) ? FinancialAccount::query()->find($fromId) : null;
                $toCurrency = $to?->getAttribute('currency_code');

                // An account of no currency of its own takes any; one of a currency only that one.
                if ($from !== null && is_string($toCurrency) && $toCurrency !== $from->getAttribute('currency_code')) {
                    $fail(__('tax-romania::wallet.move_currency'));
                }
            }],
            // Positive whole minor units: a move has a direction already, out of the first account.
            'amount_minor' => ['required', 'integer', 'min:1'],
            // Money is moved when it has been: a day still to come is a plan, not a movement.
            'booked_at' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            // The payouts ticked to move, marked as moved by it. Whether each can be is the ledger's to
            // say, under the account's lock — the action's.
            'transaction_ids' => ['sometimes', 'array', 'max:500'],
            'transaction_ids.*' => ['required', 'uuid', 'distinct'],
        ]);
        /** @var list<string> $payoutIds */
        $payoutIds = array_values(array_map(strval(...), (array) ($validated['transaction_ids'] ?? [])));

        try {
            $halves = $move(
                subjectId: $tenant->currentTenantId(),
                fromAccountId: (string) $validated['from_account_id'],
                toAccountId: (string) $validated['to_account_id'],
                amountMinor: (int) $validated['amount_minor'],
                bookedAt: (string) $validated['booked_at'],
                actorId: self::actorId($request),
                payoutIds: $payoutIds,
            );
        } catch (MoveExceedsBalanceException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'reason' => MoveExceedsBalanceException::REASON,
            ], 409);
        } catch (MoveNotPossibleException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'reason' => MoveNotPossibleException::REASON,
            ], 422);
        }

        return response()->json(['out_id' => $halves['out']->id, 'in_id' => $halves['in']->id], 201);
    }

    private static function actorId(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_scalar($id) ? (string) $id : null;
    }
}
