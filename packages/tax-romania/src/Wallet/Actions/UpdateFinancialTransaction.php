<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Wallet\Actions;

use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Kern\TaxRomania\TaxEngine\Services\FinalYearGuard;
use Kern\TaxRomania\Wallet\Enums\MoneyDirection;
use Kern\TaxRomania\Wallet\Enums\RecordSource;
use Kern\TaxRomania\Wallet\Enums\WalletAuditEvent;
use Kern\TaxRomania\Wallet\Exceptions\PartOfAMoveException;
use Kern\TaxRomania\Wallet\Exceptions\SystemTransactionException;
use Kern\TaxRomania\Wallet\Exceptions\ZeroAmountTransactionException;
use Kern\TaxRomania\Wallet\Models\FinancialTransaction;
use Kern\TaxRomania\Wallet\Services\CounterpartyDirectory;
use Kern\TaxRomania\Wallet\Services\WalletAudit;

/**
 * Edits a transaction — a typo in a date, a description, or an amount entered wrong.
 *
 * Null means "leave unchanged" on every field, so a PATCH that only fixes the date cannot blank the
 * counterparty. `account_id` is not editable: a transaction belongs to the account it happened in,
 * and moving it between accounts silently changes two balances at once — the honest correction is to
 * delete it and record it where it belongs. The currency *is* editable: a payment typed as RON that
 * was made in USD is the same transaction with a mistake in it, and balances are kept per currency,
 * so correcting it moves the figure to the right total without touching any other.
 *
 * The amount stays signed, and zero stays refused: zero is never a real movement, and a row that
 * says nothing happened is a row the rental matcher and every future importer must consider and can
 * never match.
 *
 * The audit payload carries the amount and dates because those are stored in clear and are what a
 * later question is about. The description and counterparty are encrypted, so only the fact that
 * they changed is recorded — see `WalletAudit`.
 */
final readonly class UpdateFinancialTransaction
{
    public function __construct(
        private WalletAudit $audit,
        private CounterpartyDirectory $rules,
        private FinalYearGuard $finalYears,
    ) {
    }

    /**
     * @param  list<string>|null  $tagIds  null leaves the tags alone; an empty list clears them
     */
    public function __invoke(
        FinancialTransaction $transaction,
        ?int $amountMinor = null,
        ?string $bookedAt = null,
        ?string $description = null,
        ?string $counterparty = null,
        ?string $actorId = null,
        ?string $currencyCode = null,
        ?string $bankId = null,
        ?array $tagIds = null,
    ): FinancialTransaction {
        /*
         * Both years, when the date moves: taking a transaction out of a finalised year changes what that
         * year was computed from just as surely as deleting it, and dropping one into a finalised year adds
         * income nobody assessed.
         */
        $this->finalYears->assertYearIsOpen($transaction->tax_subject_id, $transaction->booked_at);

        if ($bookedAt !== null) {
            $this->finalYears->assertYearIsOpen($transaction->tax_subject_id, new DateTimeImmutable($bookedAt));
        }

        // Produced from a deposit's terms. The change belongs on the deposit, which rewrites it.
        if ($transaction->source === RecordSource::SYSTEM) {
            throw SystemTransactionException::forTransaction($transaction->id);
        }

        // One half of a move, changed alone, would disagree with the other about the money between them.
        if ($transaction->paired_transaction_id !== null) {
            throw PartOfAMoveException::forTransaction($transaction->id);
        }

        if ($amountMinor !== null && $amountMinor === 0) {
            throw ZeroAmountTransactionException::forTransaction();
        }

        return DB::transaction(function () use (
            $transaction,
            $amountMinor,
            $bookedAt,
            $description,
            $counterparty,
            $actorId,
            $currencyCode,
            $bankId,
            $tagIds,
        ): FinancialTransaction {
            $changed = [];

            if ($amountMinor !== null) {
                $transaction->amount_minor = $amountMinor;
                $changed[] = 'amount_minor';
            }

            if ($bookedAt !== null) {
                // Through the cast — see `UpdateFinancialAccount` for why.
                $transaction->setAttribute('booked_at', $bookedAt);
                $changed[] = 'booked_at';
            }

            if ($currencyCode !== null) {
                $transaction->currency_code = strtoupper($currencyCode);
                $changed[] = 'currency_code';
            }

            if ($description !== null) {
                $transaction->description_ciphertext = $description;
                $changed[] = 'description';
            }

            if ($counterparty !== null) {
                $transaction->setAttribute('counterparty_ciphertext', $counterparty === '' ? null : $counterparty);
                // The index follows the name it indexes, in the same save: a stale one would find
                // this transaction under a counterparty it no longer names.
                $transaction->counterparty_blind_index = $this->rules->indexFor($counterparty);
                $changed[] = 'counterparty';
            }

            if ($bankId !== null) {
                // '' clears it: "no bank" is an answer, and a select has to be able to give it.
                $transaction->bank_id = $bankId === '' ? null : $bankId;
                $changed[] = 'bank_id';
            }

            $transaction->save();

            // A corrected counterparty is a name the directory may never have seen. The old one is
            // left alone: other transactions may still carry it, and a directory that forgot a name
            // the moment one row stopped using it would be wrong more often than tidy.
            if ($counterparty !== null) {
                $this->rules->observe(
                    $transaction->counterparty_blind_index,
                    $counterparty,
                    MoneyDirection::ofAmount((int) $transaction->amount_minor),
                );
            }

            if ($tagIds !== null) {
                // Replace, never append: the form shows every tag the row has, so what comes back
                // is the whole answer.
                $transaction->tags()->sync(array_fill_keys(
                    $tagIds,
                    ['tax_subject_id' => $transaction->tax_subject_id],
                ));
                $changed[] = 'tags';
            }

            $this->audit->record(
                subjectId: $transaction->tax_subject_id,
                actorId: $actorId,
                eventType: WalletAuditEvent::TRANSACTION_UPDATED->value,
                resourceType: WalletAuditEvent::TRANSACTION_UPDATED->resourceType(),
                resourceId: $transaction->id,
                payload: [
                    'fields' => implode(',', $changed),
                    'amount_minor' => $transaction->amount_minor,
                    'booked_at' => $transaction->booked_at->toDateString(),
                ],
            );

            return $transaction;
        });
    }
}
