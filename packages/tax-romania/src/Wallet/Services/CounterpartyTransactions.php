<?php

declare(strict_types=1);

namespace Kern\TaxRomania\Wallet\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Kern\Platform\Tenancy\TenantScope;
use Kern\TaxRomania\Wallet\Enums\MoneyDirection;
use Kern\TaxRomania\Wallet\Enums\TransactionClassificationStatus;
use Kern\TaxRomania\Wallet\Models\Counterparty;
use Kern\TaxRomania\Wallet\Models\FinancialTransaction;
use Kern\TaxRomania\Wallet\Models\TransactionSplit;

/**
 * The transactions of one counterparty, on its own side of zero — and what can be done to them.
 *
 * ## Why this exists at all
 *
 * Because a remembered answer that only governs the future is half a feature. The rule was read in
 * one place — `ApplyColumnMapping`, as a statement is imported — so deciding what a party is settled
 * every row that arrived *after* the decision and none that arrived before it. A person who
 * classified one of 245 identical receipts saw one row change and assumed the other 244 would
 * follow, which is the only reasonable thing to assume: remembering an answer is pointless if the
 * ledger it describes keeps disagreeing with it.
 *
 * ## What it will not touch, unless told to
 *
 * A transaction that already has a split. That split is somebody's answer — theirs, or a model's
 * they accepted — and a rule set later does not get to overrule it by default. The counterparty's
 * own answer follows the same rule in {@see CounterpartyDirectory::remember()}.
 *
 * `$replace` lifts that, and only the parties screen passes it, after telling the person how many
 * answers it would overwrite. The distinction cannot be drawn in the data: a split records no
 * author, so nothing here can tell a model's answer from the taxpayer's. Replacing is therefore a
 * decision somebody makes in front of a number, not one this service makes on their behalf.
 *
 * Tags are added rather than replaced, for the same reason: a tag on a row is a person's.
 *
 * ## Direction
 *
 * A counterparty row is per direction, so only rows on that side are touched. Money out to a person
 * being a loan says nothing about money in from them — which is exactly the case this was written
 * for, where `OUT` was `LOAN` and `IN` was still unanswered.
 */
final readonly class CounterpartyTransactions
{
    /** How many of a payee's rows one round of {@see applyAnswer()} writes at once. */
    private const int APPLY_CHUNK = 500;

    /** How many of the most recent answered transactions {@see answeredLines()} reads, for all its payees together. */
    private const ANSWERED_LINES_READ = 5000;

    /**
     * @param  list<string>  $tagIds
     * @param  bool  $replace  also over answers already given — see the note above
     * @return int how many transactions took the answer
     */
    public function applyAnswer(
        string $subjectId,
        Counterparty $counterparty,
        ?string $category,
        array $tagIds = [],
        bool $replace = false,
    ): int {
        if ($category === null && $tagIds === []) {
            return 0;
        }

        $touched = 0;

        // A chunk at a time, each written in a handful of statements whatever its size: a payee's
        // hundreds of rows took five queries each, one by one.
        $this->rowsFor($subjectId, $counterparty)->select(['id', 'amount_minor'])->chunkById(self::APPLY_CHUNK, function (Collection $rows) use ($subjectId, $category, $tagIds, $replace, &$touched): void {
            $amounts = [];

            foreach ($rows as $row) {
                $amounts[$row->id] = $row->amount_minor;
            }

            /** @var list<string> $splitOf */
            $splitOf = self::splits($subjectId)->whereIn('transaction_id', array_keys($amounts))->distinct()->pluck('transaction_id')->all();
            $answered = array_flip($splitOf);
            // A row already answered keeps its answer unless the person asked to replace it; tags alone
            // go on every row.
            $taking = $category !== null && ! $replace ? array_diff_key($amounts, $answered) : $amounts;

            if ($category !== null && $taking !== []) {
                $ids = array_map(strval(...), array_keys($taking));

                // The whole answer goes, not just the first split: a transaction divided between two
                // categories is one answer, and leaving half of it beside the new one would make the
                // amounts stop adding up to the transaction.
                self::splits($subjectId)->whereIn('transaction_id', array_values(array_intersect($ids, array_keys($answered))))->delete();
                self::splits($subjectId)->insert(array_map(static fn (string $id): array => [
                    'id' => (string) Str::uuid7(),
                    'tax_subject_id' => $subjectId,
                    'transaction_id' => $id,
                    'amount_minor' => $taking[$id],
                    'category_code' => $category,
                    'country_code' => null,
                ], $ids));
                FinancialTransaction::query()->withoutGlobalScope(TenantScope::class)->where('tax_subject_id', $subjectId)->whereKey($ids)
                    ->update(['classification_status' => TransactionClassificationStatus::CLASSIFIED->value, ]);
            }

            if ($tagIds !== []) {
                $tagged = $category === null ? $amounts : $taking;
                DB::table('transaction_tags')->insertOrIgnore(array_merge(...array_map(
                    static fn (string $id): array => array_map(static fn (string $tagId): array => ['transaction_id' => $id, 'tag_id' => $tagId, 'tax_subject_id' => $subjectId], $tagIds),
                    array_map(strval(...), array_keys($tagged)),
                )));
            }

            $touched += count($category === null ? $amounts : $taking);
        });

        return $touched;
    }

    /**
     * How many of each counterparty's rows already carry an answer.
     *
     * Asked before a rule is saved, so the screen can say what replacing it would cost in the one
     * place a person can still change their mind. A split records no author, so this cannot say
     * whether those answers are the taxpayer's or a model's — which is exactly why the number is put
     * in front of them rather than acted on quietly.
     *
     * For a page of counterparties, in one query rather than one per rule: by blind index, then by
     * direction, as {@see rowsFor()} splits them (a negative amount is OUT). A party with no answered
     * row in a direction is absent from it.
     *
     * @param  list<string>  $blindIndexes
     * @return array<string, array<string, int>> count by blind index, then by `MoneyDirection` value
     */
    public function answeredCounts(string $subjectId, array $blindIndexes): array
    {
        $out = MoneyDirection::OUT->value;
        $in = MoneyDirection::IN->value;

        $rows = FinancialTransaction::query()
            ->withoutGlobalScope(TenantScope::class)
            ->where('tax_subject_id', $subjectId)
            ->whereIn('counterparty_blind_index', $blindIndexes)
            ->whereHas('splits')
            ->selectRaw("counterparty_blind_index, case when amount_minor < 0 then '{$out}' else '{$in}' end as direction, count(*) as answered")
            ->groupBy('counterparty_blind_index', 'direction')
            ->toBase()
            ->get();

        $counts = [];

        foreach ($rows as $row) {
            $counts[(string) $row->counterparty_blind_index][(string) $row->direction] = (int) $row->answered;
        }

        return $counts;
    }

    /**
     * What this taxpayer's earlier transactions under these counterparties said, and the answer each was given:
     * its statement line, its one category and its tags, newest first, at most `$perCounterparty` distinct lines
     * for each counterparty and direction.
     *
     * Asked when a statement is put to a model a transaction at a time, so a payee already known is not looked
     * at as if for the first time: "SALARIU" went to one category last year and "DIVIDENDE" to another. A
     * transaction split between categories is left out — it is no one answer for its line — and so is one with
     * no answer yet, and a line answered two ways. Only the most recent transactions are read. A split records no
     * author, so these are earlier answers, not necessarily the taxpayer's.
     *
     * The lines are decrypted and returned as they are: masking them before they reach a model is the caller's
     * rule, as for {@see descriptionsFor()}.
     *
     * @param  list<string>  $blindIndexes
     * @return array<string, list<array{line: string, category: string, tags: list<string>}>> keyed as {@see CounterpartyDirectory::key()}
     */
    public function answeredLines(string $subjectId, array $blindIndexes, int $perCounterparty): array
    {
        if ($blindIndexes === [] || $perCounterparty < 1) {
            return [];
        }

        /** @var array<string, array<string, array{line: string, category: string, tags: list<string>, mixed: bool}>> $answered */
        $answered = [];

        $transactions = FinancialTransaction::query()
            ->withoutGlobalScope(TenantScope::class)
            ->where('tax_subject_id', $subjectId)
            ->whereIn('counterparty_blind_index', $blindIndexes)
            ->where('classification_status', TransactionClassificationStatus::CLASSIFIED)
            ->with(['splits', 'tags'])
            ->orderByDesc('booked_at')
            ->orderByDesc('id')
            // The recent past is what is asked about: a card processor paid daily for years is not read whole.
            ->limit(self::ANSWERED_LINES_READ)
            ->get();

        foreach ($transactions as $transaction) {
            $key = CounterpartyDirectory::key((string) $transaction->counterparty_blind_index, MoneyDirection::ofAmount($transaction->amount_minor));
            $line = trim($transaction->description_ciphertext);
            $categories = array_values(array_unique(array_map(
                static fn (TransactionSplit $split): string => $split->category_code,
                $transaction->splits->all(),
            )));

            if ($line === '' || count($categories) !== 1) {
                continue;
            }

            if (isset($answered[$key][$line])) {
                // The same line answered two ways is no one answer for it.
                $answered[$key][$line]['mixed'] = $answered[$key][$line]['mixed'] || $answered[$key][$line]['category'] !== $categories[0];

                continue;
            }

            if (count($answered[$key] ?? []) < $perCounterparty) {
                $answered[$key][$line] = [
                    'line' => $line,
                    'category' => $categories[0],
                    'tags' => array_values($transaction->tags->map(static fn ($tag): string => (string) $tag->name_ciphertext)->all()),
                    'mixed' => false,
                ];
            }
        }

        return array_map(
            static fn (array $lines): array => array_values(array_map(
                static fn (array $line): array => ['line' => $line['line'], 'category' => $line['category'], 'tags' => $line['tags']],
                array_filter($lines, static fn (array $line): bool => ! $line['mixed']),
            )),
            $answered,
        );
    }

    /**
     * The distinct statement lines seen under this counterparty, newest first.
     *
     * Returns decrypted strings rather than the rows holding them, for the same boundary reason as
     * `countFor`. The caller masks them before they reach a model; masking is that module's rule,
     * and reading the column is this one's.
     *
     * @return list<string>
     */
    public function descriptionsFor(string $subjectId, Counterparty $counterparty, int $limit): array
    {
        $lines = [];

        foreach ($this->rowsFor($subjectId, $counterparty)->orderBy('id')->cursor() as $transaction) {
            $line = (string) $transaction->description_ciphertext;

            if ($line !== '' && ! in_array($line, $lines, true)) {
                $lines[] = $line;
            }

            if (count($lines) >= $limit) {
                break;
            }
        }

        return $lines;
    }

    /**
     * How many rows this counterparty has on its own side of zero.
     *
     * A count rather than the query that produces it: `StatementImport` asks this to tell a model how
     * much a party is worth asking about, and handing it an Eloquent builder would put a Wallet
     * persistence object into another module. `docs/AGENTS.md` §6 allows that crossing only through
     * application services and DTOs, and deptrac cannot see the difference — it checks which classes
     * a file names, not what shape they are.
     *
     * The direction rule — out is below zero, in is at or above it — therefore has exactly one
     * definition, which is the other reason not to let callers rebuild the query.
     */
    public function countFor(string $subjectId, Counterparty $counterparty): int
    {
        return $this->rowsFor($subjectId, $counterparty)->count();
    }

    /**
     * The scope is lifted and the subject named, because this runs from a queued job as well as from
     * a request — the job has no bound tenant and names the subject it was given.
     *
     * @return Builder<FinancialTransaction>
     */
    /** @return Builder<TransactionSplit> a taxpayer's splits, named explicitly: this runs for a job as well as a request */
    private static function splits(string $subjectId): Builder
    {
        return TransactionSplit::query()->withoutGlobalScope(TenantScope::class)->where('tax_subject_id', $subjectId);
    }

    /** @return Builder<FinancialTransaction> */
    private function rowsFor(string $subjectId, Counterparty $counterparty): Builder
    {
        return FinancialTransaction::query()
            ->withoutGlobalScope(TenantScope::class)
            ->where('tax_subject_id', $subjectId)
            ->where('counterparty_blind_index', $counterparty->counterparty_blind_index)
            ->where(
                'amount_minor',
                $counterparty->direction === MoneyDirection::OUT ? '<' : '>=',
                0,
            );
    }
}
