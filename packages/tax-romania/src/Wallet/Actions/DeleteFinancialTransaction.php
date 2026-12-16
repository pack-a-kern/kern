<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Wallet\Actions;

use Illuminate\Support\Facades\DB;
use Kern\TaxRomania\TaxEngine\Services\FinalYearGuard;
use Kern\TaxRomania\Wallet\Enums\RecordSource;
use Kern\TaxRomania\Wallet\Enums\WalletAuditEvent;
use Kern\TaxRomania\Wallet\Exceptions\SystemTransactionException;
use Kern\TaxRomania\Wallet\Models\FinancialTransaction;
use Kern\TaxRomania\Wallet\Models\TransactionSplit;
use Kern\TaxRomania\Wallet\Services\WalletAudit;

/**
 * Deletes a transaction and the splits that categorise it.
 *
 * Unlike an account, a transaction has nothing downstream that a tax figure was computed *through*
 * — its splits describe it and die with it. What survives is the audit entry, which records the
 * amount and date so that a figure which no longer adds up can still be explained.
 *
 * A deposit interest event may reference a transaction as its settlement, and that reference is
 * `nullOnDelete`: the interest event itself is a realised fact and must outlive the bookkeeping row
 * that happened to record its payment.
 */
final readonly class DeleteFinancialTransaction
{
    public function __construct(
        private WalletAudit $audit,
        private FinalYearGuard $finalYears,
    ) {
    }

    public function __invoke(FinancialTransaction $transaction, ?string $actorId = null): void
    {
        // Produced from a deposit's terms. The change belongs on the deposit, which rewrites it.
        if ($transaction->source === RecordSource::SYSTEM) {
            throw SystemTransactionException::forTransaction($transaction->id);
        }

        /*
         * A year marked final cannot lose a transaction its figures were computed from. Here rather than in
         * the controller, because an importer and the duplicate-merge both reach this action without passing
         * through one.
         */
        $this->finalYears->assertYearIsOpen($transaction->tax_subject_id, $transaction->booked_at);

        /*
         * Half of a move goes with its other half: money that left without arriving is a balance wrong by
         * that much. Both halves are on one day, so the year asked about above is theirs too. Each is
         * audited as the deletion it is, naming the other.
         */
        $halves = [$transaction];

        if ($transaction->paired_transaction_id !== null) {
            $pair = FinancialTransaction::query()->find($transaction->paired_transaction_id);

            if ($pair !== null) {
                $halves[] = $pair;
            }
        }

        // Read before deleting: afterwards the audit entries are the only trace left.
        $facts = array_map(static fn (FinancialTransaction $half): array => [
            'id' => $half->id,
            'subject_id' => $half->tax_subject_id,
            // The same three facts as ever; a half of a move also names the other half.
            'payload' => [
                'amount_minor' => $half->amount_minor,
                'currency_code' => $half->currency_code,
                'booked_at' => $half->booked_at->toDateString(),
                ...($half->paired_transaction_id === null ? [] : ['paired_transaction_id' => $half->paired_transaction_id]),
            ],
        ], $halves);

        DB::transaction(static function () use ($halves): void {
            foreach ($halves as $half) {
                TransactionSplit::query()->where('transaction_id', $half->id)->delete();
            }

            FinancialTransaction::query()->whereKey(array_map(static fn (FinancialTransaction $half): string => $half->id, $halves))->delete();
        });

        foreach ($facts as $fact) {
            $this->audit->record(
                subjectId: $fact['subject_id'],
                actorId: $actorId,
                eventType: WalletAuditEvent::TRANSACTION_DELETED->value,
                resourceType: WalletAuditEvent::TRANSACTION_DELETED->resourceType(),
                resourceId: $fact['id'],
                payload: $fact['payload'],
            );
        }
    }
}
