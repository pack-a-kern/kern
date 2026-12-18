<?php

declare(strict_types=1);

namespace Kern\TaxRomania\StatementImport\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Kern\Platform\Crypto\Casts\Encrypted;
use Kern\Platform\Crypto\Concerns\FillsSubjectForeignKeyFirst;
use Kern\Platform\Crypto\Concerns\HasUuidPrimaryKey;
use Kern\Platform\Crypto\Contracts\EncryptsWithSubjectDek;
use Kern\Platform\Tenancy\ScopedToTenant;
use Kern\Platform\Tenancy\TenantScope;
use Kern\TaxRomania\StatementImport\Enums\ClassificationMode;
use Kern\TaxRomania\StatementImport\Enums\MappingSource;
use Kern\TaxRomania\StatementImport\Enums\StatementFormat;
use Kern\TaxRomania\StatementImport\Enums\StatementImportStatus;
use Kern\TaxRomania\StatementImport\Exceptions\ImportNotOpenException;

/**
 * `statement_imports` — one bank statement on its way from a file to transactions.
 *
 * `preview_ciphertext` is the one encrypted column: the columns and first rows the mapping screen
 * shows are the statement itself. Everything else here is state and counts.
 *
 * @property string $id
 * @property string $tax_subject_id
 * @property string $account_id
 * @property string|null $bank_id
 * @property string|null $document_id
 * @property StatementFormat|null $format
 * @property string|null $sheet
 * @property StatementImportStatus $status
 * @property string|null $failure_reason
 * @property string|null $preview_ciphertext
 * @property array<string, mixed>|null $column_mapping
 * @property MappingSource|null $mapping_source
 * @property int $row_count
 * @property int $duplicate_count
 * @property int $excluded_count
 * @property int $imported_count
 * @property int $lines_read
 * @property int $lines_folded
 * @property int $lines_skipped
 * @property string|null $ai_failure_reason
 * @property string|null $created_by
 * @property \Illuminate\Support\Carbon|null $imported_at
 */
final class StatementImport extends Model implements EncryptsWithSubjectDek
{
    use FillsSubjectForeignKeyFirst;
    use HasUuidPrimaryKey;
    use ScopedToTenant;

    protected $table = 'statement_imports';

    /** @var list<string> */
    protected $fillable = [
        'tax_subject_id',
        'account_id',
        'bank_id',
        'document_id',
        'format',
        'sheet',
        'status',
        'failure_reason',
        'preview_ciphertext',
        'column_mapping',
        'mapping_source',
        'row_count',
        'duplicate_count',
        'excluded_count',
        'imported_count',
        'lines_read',
        'lines_folded',
        'lines_skipped',
        'ai_failure_reason',
        'created_by',
        'imported_at',
    ];

    /** @var array<string, string> */
    protected $casts = [
        'format' => StatementFormat::class,
        'status' => StatementImportStatus::class,
        'mapping_source' => MappingSource::class,
        'preview_ciphertext' => Encrypted::class,
        'column_mapping' => 'array',
        'imported_at' => 'datetime',
    ];

    /**
     * Failures that reading the file again can cure: the converter or the reader was down, or the
     * reading broke part-way. A file that was refused for what it is — a scan, a password — is not
     * among them, because it would be refused again.
     */
    private const array FAILURES_WORTH_RETRYING = ['CONVERSION_FAILED', 'CONVERSION_EMPTY', 'READER_UNAVAILABLE', 'READ_FAILED'];

    public function encryptionSubjectId(): string
    {
        return $this->tax_subject_id;
    }

    /** Whether reading the stored file again makes sense: open, or failed for a passing reason, with nothing written. */
    public function canReadAgain(): bool
    {
        return $this->status->isOpen()
            || ($this->status === StatementImportStatus::FAILED
                && $this->imported_count === 0
                && in_array($this->failure_reason, self::FAILURES_WORTH_RETRYING, true));
    }

    /**
     * The columns, sample rows and labels the mapping screen draws, as they were read.
     *
     * The labels are what makes the screen answerable for a statement whose fields live on detail
     * lines: a person picks `Tranzactie la` from what the file actually contains, rather than typing
     * it and finding out it read nothing.
     *
     * @return array{columns: list<array<string, mixed>>, rows: list<list<string>>, labels: list<array<string, mixed>>, ai_answer: array<string, mixed>|null, classification: array<string, mixed>|null, conversion: array<string, mixed>|null, bank_source: string|null, payees: array<string, mixed>|null, layout: string|null, holder: string|null}
     */
    public function preview(): array
    {
        $decoded = json_decode(is_string($this->preview_ciphertext) ? $this->preview_ciphertext : '', true);

        if (! is_array($decoded)) {
            return ['columns' => [], 'rows' => [], 'labels' => [], 'ai_answer' => null, 'classification' => null, 'conversion' => null, 'bank_source' => null, 'payees' => null, 'layout' => null, 'holder' => null];
        }

        /** @var array{columns: list<array<string, mixed>>, rows: list<list<string>>, labels: list<array<string, mixed>>, ai_answer: array<string, mixed>|null, classification: array<string, mixed>|null, conversion: array<string, mixed>|null, bank_source: string|null, payees: array<string, mixed>|null, layout: string|null, holder: string|null} $preview */
        $preview = [
            'columns' => is_array($decoded['columns'] ?? null) ? array_values($decoded['columns']) : [],
            'rows' => is_array($decoded['rows'] ?? null) ? array_values($decoded['rows']) : [],
            'labels' => is_array($decoded['labels'] ?? null) ? array_values($decoded['labels']) : [],
            // What the model replied when it was asked how this file is built. Structure only.
            'ai_answer' => is_array($decoded['ai_answer'] ?? null) ? $decoded['ai_answer'] : null,
            // The counterparty calls: how many to expect, and for each, what was sent and replied.
            'classification' => is_array($decoded['classification'] ?? null) ? $decoded['classification'] : null,
            // How a PDF became the table, when the provider converted it. Null when read here.
            'conversion' => is_array($decoded['conversion'] ?? null) ? $decoded['conversion'] : null,
            // IBAN, AI or LAYOUT when the bank was found; null when a person chose it, or nothing was found.
            'bank_source' => is_string($decoded['bank_source'] ?? null) ? $decoded['bank_source'] : null,
            // The known layout the file was recognised as and read by (`config/statement_layouts.php`).
            'layout' => is_string($decoded['layout'] ?? null) ? $decoded['layout'] : null,
            // The account holder as that layout's masthead names them: the payee of their own money.
            'holder' => is_string($decoded['holder'] ?? null) ? $decoded['holder'] : null,
            // The payee-cleaning gate: null before the rows are staged, then a small state blob the
            // review screen reads to show the clean/continue choice and the cleaning progress.
            'payees' => is_array($decoded['payees'] ?? null) ? $decoded['payees'] : null,
        ];

        return $preview;
    }

    /**
     * Counterparty calls are about to be worked out, and nothing about them is known yet.
     *
     * Recorded the moment the rows are staged, before the job that plans the calls has run. Without
     * it the screen would still hold the previous round — finished — and show a review that is about
     * to be rewritten under the person reading it.
     */
    public function queueClassification(): void
    {
        $this->changePreview(static function (array $preview): array {
            $preview['classification'] = [
                'run' => null,
                'expected' => null,
                'counterparties' => null,
                'failure' => null,
                'batches' => [],
                // The chosen mode survives a re-queue — asking again keeps the way the person picked.
                'mode' => self::currentMode($preview),
                'choice' => null,
            ];

            return $preview;
        });
    }

    /**
     * The categorization gate opens: the model round waits on the person choosing how to ask —
     * one answer per payee, or one per transaction.
     *
     * Recorded in place of starting the calls, the way {@see openPayeeGate()} holds the screen before
     * this one. The review stays withheld until the choice is made and the round it starts is over.
     */
    public function awaitCategorizationChoice(): void
    {
        $this->changePreview(static function (array $preview): array {
            $preview['classification'] = [
                'run' => null,
                'expected' => null,
                'counterparties' => null,
                'failure' => null,
                'batches' => [],
                'mode' => null,
                'choice' => 'pending',
            ];

            return $preview;
        });
    }

    /**
     * Take the gate from `pending` to the chosen mode, once, under the row lock — answering whether this
     * call is the one that moved it, so a double-click or a race starts the round only once.
     */
    public function chooseCategorizationMode(ClassificationMode $mode): bool
    {
        return $this->withLockedPreview(static function (array $preview) use ($mode) {
            $classification = is_array($preview['classification'] ?? null) ? $preview['classification'] : [];

            if (($classification['choice'] ?? null) !== 'pending') {
                return false;
            }

            $classification['mode'] = $mode->value;
            $classification['choice'] = null;
            $preview['classification'] = $classification;

            return $preview;
        });
    }

    /** The mode this import's round was asked in, or null before a choice is made. */
    public function classificationMode(): ?ClassificationMode
    {
        $classification = $this->preview()['classification'];
        $mode = is_array($classification) ? ($classification['mode'] ?? null) : null;

        return is_string($mode) ? ClassificationMode::tryFrom($mode) : null;
    }

    /**
     * The mode held in a preview blob, defaulting to null — read when a round is (re)started.
     *
     * @param  array<string, mixed>  $preview
     */
    private static function currentMode(array $preview): ?string
    {
        $classification = is_array($preview['classification'] ?? null) ? $preview['classification'] : null;
        $mode = $classification === null ? null : ($classification['mode'] ?? null);

        return is_string($mode) ? $mode : null;
    }

    /**
     * A new round of counterparty calls, replacing any earlier one.
     *
     * Kept beside the preview rather than in columns of its own: it is the same kind of thing — what
     * the model was shown and what it said — encrypted for the same reason, and read by the same
     * screen.
     */
    public function startClassification(string $run, int $expected, int $counterparties = 0, ?string $failure = null): void
    {
        $this->changePreview(static function (array $preview) use ($run, $expected, $counterparties, $failure): array {
            $preview['classification'] = [
                'run' => $run,
                'expected' => $expected,
                'counterparties' => $counterparties,
                'failure' => $failure,
                'batches' => [],
                'mode' => self::currentMode($preview),
                'choice' => null,
            ];

            return $preview;
        });
    }

    /**
     * One finished call, if it belongs to the current round.
     *
     * @param  array{sent: array<string, mixed>|null, reply: array<string, mixed>|null, failure: string|null}  $batch
     */
    public function recordClassificationBatch(string $run, array $batch): void
    {
        $this->changePreview(static function (array $preview) use ($run, $batch): array {
            $classification = is_array($preview['classification'] ?? null) ? $preview['classification'] : null;

            if ($classification === null || ($classification['run'] ?? null) !== $run) {
                return $preview;
            }

            $batches = is_array($classification['batches'] ?? null) ? array_values($classification['batches']) : [];
            $batches[] = $batch;
            $classification['batches'] = $batches;
            $preview['classification'] = $classification;

            return $preview;
        });
    }

    /**
     * Whether a round of model calls has just finished — every call it planned has come back.
     *
     * Only a round that made calls: one that had nothing to ask, or could not ask at all, ends in
     * the same moment a person pressed Continue, while they are still on the page.
     */
    public function classificationFinished(): bool
    {
        $classification = $this->preview()['classification'];
        $expected = $classification['expected'] ?? null;
        $batches = $classification['batches'] ?? [];

        return is_int($expected) && $expected > 0 && is_array($batches) && count($batches) >= $expected;
    }

    /** Whether a batch made for this round should still write anything. */
    public function isClassificationRun(string $run): bool
    {
        $classification = $this->preview()['classification'];

        return $classification !== null && ($classification['run'] ?? null) === $run;
    }

    /**
     * The payee-cleaning gate opens.
     *
     * Recorded the moment the rows are staged, in place of starting the model calls: those wait
     * behind it now, so a person decides whether to tidy the statement's names before anything is
     * asked about them.
     */
    public function openPayeeGate(): void
    {
        $this->changePreview(static function (array $preview): array {
            $preview['payees'] = ['state' => 'pending', 'done' => 0, 'total' => 0, 'changed' => null];

            return $preview;
        });
    }

    /**
     * Atomically take the gate from awaiting (`pending` or `failed`) to the blob `$next` returns, under
     * the row lock, answering whether this call is the one that moved it.
     *
     * The read of the current state and the write of the new one are a single locked step, so when two
     * requests race on the same import — two "clean"s, or a "clean" and a "skip" — only the first moves
     * the gate and the loser is told `false`. That is what keeps the external clean and the model round
     * from being started twice: a caller does its work only when it won the transition. The awaiting set
     * is `pending` (never chosen) and `failed` (a clean that could not be reached, from which the person
     * may try again or go on); `cleaning`, `done` and `skipped` are already past the gate and decline.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $next  given the current gate blob, returns the new one
     */
    public function transitionPayeeGateIfAwaiting(callable $next): bool
    {
        return $this->withLockedPreview(static function (array $preview) use ($next) {
            $gate = is_array($preview['payees'] ?? null) ? $preview['payees'] : [];

            if (! in_array($gate['state'] ?? null, ['pending', 'failed'], true)) {
                return false;
            }

            $preview['payees'] = $next($gate);

            return $preview;
        });
    }

    /** Cleaning has reached this many of its rows — what the progress bar reads. */
    public function advancePayeeClean(int $done, int $total): void
    {
        $this->changePreview(static function (array $preview) use ($done, $total): array {
            $preview['payees'] = ['state' => 'cleaning', 'done' => $done, 'total' => $total, 'changed' => null];

            return $preview;
        });
    }

    /** Cleaning finished, having rewritten this many rows. */
    public function finishPayeeClean(int $changed, int $total): void
    {
        $this->changePreview(static function (array $preview) use ($changed, $total): array {
            $preview['payees'] = ['state' => 'done', 'done' => $total, 'total' => $total, 'changed' => $changed];

            return $preview;
        });
    }

    /** The person went on without cleaning (`skipped`), or the cleaner could not be reached (`failed`). */
    public function closePayeeGate(string $state): void
    {
        $this->changePreview(static function (array $preview) use ($state): array {
            $previous = is_array($preview['payees'] ?? null) ? $preview['payees'] : [];
            $preview['payees'] = [
                'state' => $state,
                'done' => $previous['done'] ?? 0,
                'total' => $previous['total'] ?? 0,
                'changed' => $previous['changed'] ?? null,
            ];

            return $preview;
        });
    }

    /**
     * Rewrites the stored preview under a row lock.
     *
     * Locked because two writers exist — the round starting and a batch finishing — and a read-modify
     * -write without it would let one overwrite the other.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $change
     */
    private function changePreview(callable $change): void
    {
        $this->withLockedPreview($change);
    }

    /**
     * Reads the stored preview under a row lock, applies `$change`, and writes the result back.
     *
     * The lock spans the whole read-modify-write, so this is where a compare-and-set lives too: a
     * `$change` that returns `false` instead of an array leaves the preview untouched, letting a caller
     * decide — against the freshly locked state, not a stale in-memory copy — whether to act at all.
     * Answers whether a write happened.
     *
     * @param  callable(array<string, mixed>): (array<string, mixed>|false)  $change
     */
    private function withLockedPreview(callable $change): bool
    {
        return (bool) DB::transaction(function () use ($change): bool {
            $fresh = self::withoutGlobalScope(TenantScope::class)->lockForUpdate()->findOrFail($this->id);
            $decoded = json_decode(is_string($fresh->preview_ciphertext) ? $fresh->preview_ciphertext : '', true);

            /** @var array<string, mixed> $current */
            $current = is_array($decoded) ? $decoded : [];

            $next = $change($current);
            if ($next === false) {
                return false;
            }

            $fresh->preview_ciphertext = json_encode($next, JSON_THROW_ON_ERROR);
            $fresh->save();

            $this->preview_ciphertext = $fresh->preview_ciphertext;

            return true;
        });
    }

    /**
     * The bank a person chose on the mapping screen — or none.
     *
     * Once a person has answered, the answer is theirs: the "found from the IBAN" note beside it no
     * longer describes it, so it goes.
     */
    public function chooseBank(?string $bankId): void
    {
        if (! $this->status->isOpen()) {
            throw ImportNotOpenException::forImport($this->id);
        }

        if ($bankId === $this->bank_id) {
            return;
        }

        $this->bank_id = $bankId;
        $this->save();

        $this->changePreview(static function (array $preview): array {
            $preview['bank_source'] = null;

            return $preview;
        });
    }

    /** @return HasMany<StatementImportRow, $this> */
    public function rows(): HasMany
    {
        return $this->hasMany(StatementImportRow::class, 'import_id')->orderBy('row_number');
    }
}
