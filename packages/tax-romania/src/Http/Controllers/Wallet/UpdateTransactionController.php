<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Http\Controllers\Wallet;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Kern\Platform\Money\CurrencyCode;
use Kern\TaxRomania\Wallet\Actions\UpdateFinancialTransaction;
use Kern\TaxRomania\Wallet\Enums\RecordSource;
use Kern\TaxRomania\Wallet\Exceptions\PartOfAMoveException;
use Kern\TaxRomania\Wallet\Exceptions\SystemTransactionException;
use Kern\TaxRomania\Wallet\Models\FinancialTransaction;
use Kern\TaxRomania\Wallet\Models\Tag;
use Kern\TaxRomania\Wallet\Services\TagDirectory;

/**
 * `PATCH /api/v1/subjects/{subject}/wallet/transactions/{transaction}`.
 *
 * `sometimes` throughout: an absent key is unchanged. `account_id` and `currency_code` are not
 * accepted — moving a transaction between accounts changes two balances at once, and the honest
 * correction is to delete it and record it where it belongs.
 *
 * Tags come two ways. `tags` is the whole set, as the form sends it. `tags_add` and `tags_remove` are a
 * change to whatever the row holds when it is written — what a bulk change sends, because a set worked
 * out in the browser from rows fetched earlier would put back a tag somebody removed since, or keep one
 * it meant to take off. The change is applied to the row as it is now, under a lock; a row it leaves as
 * it was is not written, so its history does not say it was changed to what it already was.
 */
final class UpdateTransactionController
{
    /** As many as the form's own set may hold, so the two ways in cannot disagree. */
    private const int MAX_TAGS = 10;

    public function __invoke(
        Request $request,
        string $subject,
        string $transaction,
        UpdateFinancialTransaction $update,
        TagDirectory $tags,
    ): JsonResponse {
        $model = FinancialTransaction::query()->findOrFail($transaction);

        $validated = $request->validate([
            // Signed minor units. Zero is refused here and again in the action, which importers and
            // document parsers also reach.
            'amount_minor' => ['sometimes', 'integer', 'not_in:0'],
            'booked_at' => ['sometimes', 'date'],
            'description' => ['sometimes', 'string', 'max:500'],
            'counterparty' => ['sometimes', 'nullable', 'string', 'max:200'],
            // A payment typed in the wrong currency is the same payment with a mistake in it.
            'currency_code' => ['sometimes', ...CurrencyCode::rules()],
            // Null clears the bank: "no bank" is an answer a select has to be able to give.
            'bank_id' => ['sometimes', 'nullable', 'uuid'],
            // The whole set, not an addition: the form shows every tag the row has.
            'tags' => ['sometimes', 'array', 'max:' . self::MAX_TAGS, 'prohibits:tags_add,tags_remove'],
            'tags.*' => ['string', 'max:' . TagDirectory::MAX_LENGTH],
            // Or a change to the set the row has — see the class note.
            'tags_add' => ['sometimes', 'array', 'max:' . self::MAX_TAGS],
            'tags_add.*' => ['string', 'max:' . TagDirectory::MAX_LENGTH],
            'tags_remove' => ['sometimes', 'array', 'max:' . self::MAX_TAGS],
            'tags_remove.*' => ['string', 'max:' . TagDirectory::MAX_LENGTH],
        ]);

        // Every path, the tags-only one included: half of a move is not changed alone.
        if ($model->paired_transaction_id !== null) {
            return self::moveRefusal(PartOfAMoveException::forTransaction($model->id));
        }

        if (array_key_exists('tags_add', $validated) || array_key_exists('tags_remove', $validated)) {
            if ($model->source === RecordSource::SYSTEM) {
                return $this->systemRefusal($model);
            }

            return $this->retag(
                $model,
                $update,
                $tags,
                self::names($validated['tags_add'] ?? []),
                self::names($validated['tags_remove'] ?? []),
                $this->actorId($request),
            );
        }

        try {
            $update(
                transaction: $model,
                amountMinor: array_key_exists('amount_minor', $validated) ? (int) $validated['amount_minor'] : null,
                bookedAt: $this->optional($validated, 'booked_at'),
                description: $this->optional($validated, 'description'),
                counterparty: array_key_exists('counterparty', $validated)
                    ? (string) ($validated['counterparty'] ?? '')
                    : null,
                actorId: $this->actorId($request),
                currencyCode: $this->optional($validated, 'currency_code'),
                bankId: array_key_exists('bank_id', $validated)
                    ? (string) ($validated['bank_id'] ?? '')
                    : null,
                tagIds: array_key_exists('tags', $validated)
                    ? $tags->idsFor(is_array($validated['tags'])
                        ? array_values(array_filter($validated['tags'], is_string(...)))
                        : [])
                    : null,
            );
        } catch (SystemTransactionException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'reason' => 'SYSTEM_TRANSACTION',
            ], 409);
        } catch (PartOfAMoveException $exception) {
            // Paired between the check above and the lock — the backstop, answered the same way.
            return self::moveRefusal($exception);
        }

        return response()->json(['id' => $model->id]);
    }

    private static function moveRefusal(PartOfAMoveException $exception): JsonResponse
    {
        return response()->json(['message' => $exception->getMessage(), 'reason' => PartOfAMoveException::REASON], 409);
    }

    /**
     * Tags put on and taken off the row as it is when written. Refused, with nothing written, where the
     * result would hold more than a row may; a tag created for it then goes with the transaction.
     *
     * @param  list<string>  $add
     * @param  list<string>  $remove
     */
    private function retag(
        FinancialTransaction $model,
        UpdateFinancialTransaction $update,
        TagDirectory $tags,
        array $add,
        array $remove,
        ?string $actorId,
    ): JsonResponse {
        $changed = DB::transaction(function () use ($model, $update, $tags, $add, $remove, $actorId): bool {
            $locked = FinancialTransaction::query()->lockForUpdate()->findOrFail($model->id);

            $current = array_values(array_map(
                static fn (Tag $tag): string => $tag->id,
                $locked->tags()->get(['tags.id'])->all(),
            ));
            $removing = $tags->existingIdsFor($remove);
            $next = array_values(array_unique([
                ...array_values(array_diff($current, $removing)),
                ...$tags->idsFor($add),
            ]));

            sort($current);
            $sorted = $next;
            sort($sorted);

            if ($sorted === $current) {
                return false;
            }

            if (count($next) > self::MAX_TAGS) {
                throw ValidationException::withMessages([
                    'tags_add' => trans('validation.max.array', ['attribute' => 'tags', 'max' => self::MAX_TAGS]),
                ]);
            }

            $update(transaction: $locked, actorId: $actorId, tagIds: $next);

            return true;
        });

        return response()->json(['id' => $model->id, 'changed' => $changed]);
    }

    /**
     * @return list<string>
     */
    private static function names(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }

    private function systemRefusal(FinancialTransaction $model): JsonResponse
    {
        return response()->json([
            'message' => SystemTransactionException::forTransaction($model->id)->getMessage(),
            'reason' => 'SYSTEM_TRANSACTION',
        ], 409);
    }

    /** @param array<string, mixed> $validated */
    private function optional(array $validated, string $key): ?string
    {
        if (! array_key_exists($key, $validated)) {
            return null;
        }

        $value = $validated[$key];

        return is_scalar($value) ? (string) $value : null;
    }

    private function actorId(Request $request): ?string
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_scalar($id) ? (string) $id : null;
    }
}
