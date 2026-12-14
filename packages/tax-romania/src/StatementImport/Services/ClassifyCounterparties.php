<?php

declare(strict_types=1);

namespace Kern\TaxRomania\StatementImport\Services;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Facades\DB;
use Kern\Platform\Settings\Enums\SettingKey;
use Kern\Platform\Settings\Services\ResolveTaskModel;
use Kern\Platform\Tenancy\TenantScope;
use Kern\TaxRomania\StatementImport\DataTransferObjects\AiAnswer;
use Kern\TaxRomania\StatementImport\Enums\RowProposalSource;
use Kern\TaxRomania\StatementImport\Models\StatementImportRow;
use Kern\TaxRomania\Wallet\Enums\MoneyDirection;
use Kern\TaxRomania\Wallet\Services\CounterpartyDirectory;
use Kern\TaxRomania\Wallet\Services\CounterpartyTransactions;
use Kern\TaxRomania\Wallet\Services\TagDirectory;
use Kern\TaxRomania\Wallet\Services\TaxCategoryCatalogue;

/**
 * Asks what each counterparty is — a tax category and a few tags — and writes the answers onto rows.
 *
 * ## Unique counterparties, not rows
 *
 * A statement of 1 700 rows is a few hundred different names paid or paying, and one answer per name
 * and direction is enough. So rows are grouped first, and only the groups travel: a shop paid sixty
 * times is asked about once.
 *
 * ## What leaves this application
 *
 * For each group: its direction, the counterparty name and a sample description with long digit runs
 * and IBANs replaced ({@see MaskedStatementText}), and how many rows share it. Names themselves are
 * sent — a shop's name is the question — and so is a person's name when that is who paid. No amounts
 * and no dates. The category codes allowed for each direction go too, so the answer is a choice from
 * a list rather than free text.
 *
 * ## Nothing here decides anything
 *
 * Every answer lands on a staged row marked `AI`, which a person then goes through. An answer that
 * does not fit the direction of the money, or is not a code this application knows, is dropped
 * rather than shown.
 *
 * ## Asking per transaction, about a payee already known
 *
 * The payee way leaves a row a remembered answer pre-filled alone. Asking per transaction looks again —
 * one payee can pay a salary and a dividend — but not blind: what is already known goes with the question.
 *
 * - A line this taxpayer's recent transactions carried, always with the same answer, takes that answer with
 *   no call at all, marked `RULE` like any remembered answer. A line answered two ways is asked about.
 * - Otherwise the entry carries the payee's remembered answer (`known`) and its earlier lines with theirs
 *   (`history`), masked like the rest, so the model keeps what fits and departs only where the line differs.
 * - A model's answer replaces a remembered pre-fill only where it is a different category that fits; a row a
 *   person changed on the review screen is never touched.
 *
 * What this adds to the payload is the same kind of thing it already carries: masked statement lines, category
 * codes and tag names. No amounts, no dates.
 *
 * @phpstan-type Group array{id: string, direction: string, name: string, descriptions: list<string>, count: int, row_ids: list<string>, payee: string|null, line: string}
 * @phpstan-type Known array{answer: array{category: string, tags: list<string>}|null, history: list<array{line: string, category: string, tags: list<string>}>}
 */
final readonly class ClassifyCounterparties
{
    public function __construct(
        private StatementAiClient $ai,
        private TaxCategoryCatalogue $categories,
        private TagDirectory $tags,
        private ConfigRepository $config,
        private CounterpartyPrompt $prompt,
        private ResolveTaskModel $resolveTaskModel,
        private CounterpartyDirectory $directory,
        private CounterpartyTransactions $earlier,
    ) {
    }

    /** How many distinct earlier lines are read for one payee and direction, to match a line against. */
    private const EARLIER_LINES = 50;

    /**
     * The rows split into the batches that will each be one call.
     *
     * Split by group, never through one, so one answer covers a whole group: by payee and direction
     * in the payee way, and additionally by statement line when asking per transaction — a shop paid
     * sixty times on the same line is still one call either way.
     *
     * @param  list<StatementImportRow>  $rows
     * @return list<list<string>> row ids, one list per call
     */
    public function batches(array $rows, bool $byLine = false): array
    {
        $size = max(1, $this->config->integer('ai.statements.classification.batch'));
        $batches = [];

        foreach (array_chunk($this->groups($rows, $byLine), $size) as $chunk) {
            $ids = [];

            foreach ($chunk as $group) {
                array_push($ids, ...$group['row_ids']);
            }

            $batches[] = $ids;
        }

        return $batches;
    }

    /**
     * How many distinct groups these rows are — what the calls ask about, and the total the progress
     * bar fills against. Counterparty-and-direction pairs the payee way; distinct lines within those
     * when asking per transaction.
     *
     * @param  list<StatementImportRow>  $rows
     */
    public function counterpartyCount(array $rows, bool $byLine = false): int
    {
        return count($this->groups($rows, $byLine));
    }

    /**
     * One call: what was sent, what came back, and why nothing did when nothing did.
     *
     * The sent payload and the reply are returned rather than logged, so the import can keep them for
     * a person checking why a counterparty got the category it got.
     *
     * @param  list<StatementImportRow>  $rows
     * @return array{sent: array<string, mixed>, reply: array<string, mixed>|null, failure: string|null}
     */
    public function classify(string $subjectId, array $rows, bool $byLine = false): array
    {
        $groups = $this->groups($rows, $byLine);
        $allowed = $this->categoriesByDirection();
        $known = [];

        if ($byLine) {
            $known = $this->known($subjectId, $groups);
            $groups = $this->answerFromEarlier($groups, $known);
        }

        $sent = [
            'categories_in' => $allowed['in'],
            'categories_out' => $allowed['out'],
            'existing_tags' => array_values($this->tags->all()),
            'counterparties' => array_map(
                fn (array $group): array => $this->entry($group, $known[$group['id']] ?? null),
                $groups,
            ),
        ];

        if ($groups === []) {
            return ['sent' => $sent, 'reply' => null, 'failure' => null];
        }

        $answer = $this->ai->ask(
            $subjectId,
            $this->prompt->system($subjectId),
            $this->prompt->instruction(),
            $sent,
            self::schema(),
            ($this->resolveTaskModel)(SettingKey::AI_STATEMENT_CLASSIFICATION_MODEL),
            $this->config->integer('ai.statements.classification.max_tokens'),
            $this->config->integer('ai.statements.timeout_seconds'),
            $this->config->string('ai.statements.classification.reasoning'),
        );

        if (! $answer->succeeded() || $answer->data === null) {
            return ['sent' => $sent, 'reply' => null, 'failure' => $answer->failure ?? AiAnswer::UNREADABLE];
        }

        $this->apply($answer->data, $groups, $byLine);

        return ['sent' => $sent, 'reply' => $answer->data, 'failure' => null];
    }

    /**
     * The shape the reply must have: one entry per counterparty it was given.
     *
     * @return array<string, mixed>
     */
    public static function schema(): array
    {
        return [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['results'],
            'properties' => [
                'results' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'additionalProperties' => false,
                        'required' => ['id'],
                        'properties' => [
                            'id' => ['type' => 'string'],
                            'category' => ['type' => ['string', 'null']],
                            /*
                             * One tag, in the schema rather than only in the prompt. The prompt tells
                             * the model its output is constrained; that claim should be true of the
                             * thing the application actually depends on.
                             */
                            'tags' => ['type' => 'array', 'maxItems' => 1, 'items' => ['type' => 'string']],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * How many distinct statement lines one counterparty may send.
     *
     * A cap rather than a limit anybody meets often: the average counterparty has one or two lines,
     * and this is for the supermarket that prints thirteen branch names.
     */
    private function maxDescriptions(): int
    {
        return max(1, $this->config->integer('ai.statements.classification.max_descriptions'));
    }

    /**
     * The rows gathered by counterparty and direction.
     *
     * Direction is part of the identity: money *to* a friend is a loan and money *from* them is its
     * repayment, and one answer for both would be wrong half the time.
     *
     * When `$byLine` is set — asking per transaction — the masked statement line joins the key, so a
     * payee's distinct lines become distinct groups and each takes its own answer, while rows that
     * say the same thing still collapse into one call. The masked line is the same text that leaves
     * in the payload, so what is grouped is exactly what the model is shown.
     *
     * @param  list<StatementImportRow>  $rows
     * @return list<Group>
     */
    private function groups(array $rows, bool $byLine = false): array
    {
        $groups = [];

        foreach ($rows as $row) {
            $name = trim((string) ($row->counterparty_ciphertext ?? ''));
            $description = trim((string) ($row->description_ciphertext ?? ''));
            $subject = $name !== '' ? $name : $description;

            if ($subject === '') {
                continue;
            }

            $direction = MoneyDirection::ofAmount((int) $row->amount_minor);
            $line = MaskedStatementText::mask($description);
            $key = mb_strtolower($subject) . '|' . $direction->value;

            if ($byLine) {
                $key .= '|' . mb_strtolower($line);
            }

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    // A short opaque id rather than the name: the reply is matched back by it, and a
                    // name echoed in both directions is one more copy of it in the payload.
                    'id' => 'c' . (string) (count($groups) + 1),
                    'direction' => $direction === MoneyDirection::OUT ? 'out' : 'in',
                    'name' => MaskedStatementText::mask($subject),
                    'descriptions' => [],
                    'count' => 0,
                    'row_ids' => [],
                    // Where its remembered answer and earlier lines are found; null for a row with no payee name.
                    'payee' => $row->counterparty_blind_index === null ? null : CounterpartyDirectory::key($row->counterparty_blind_index, $direction),
                    // The one line it stands for, asking per transaction; '' the payee way, where it stands for several.
                    'line' => $byLine ? $line : '',
                ];
            }

            $groups[$key]['count']++;
            $groups[$key]['row_ids'][] = $row->id;

            /*
             * Every distinct line, not one sample.
             *
             * One counterparty is often one merchant said several ways — a supermarket printing its
             * branch, a petrol station its number — and those add nothing. The case that matters is
             * the other one: under a person's own name sit a matured deposit, an account closure, a
             * bank transfer and a personal exchange, four different events behind one name. Sending
             * one sample meant choosing which of the four spoke for the other twenty-five rows.
             *
             * It costs little. Across a real statement the average counterparty has 1.2 distinct
             * lines; the cap is for the handful with a dozen branches. Asking per transaction, a group
             * is one line by construction, so this keeps that one.
             */
            if ($line !== ''
                && count($groups[$key]['descriptions']) < $this->maxDescriptions()
                && ! in_array($line, $groups[$key]['descriptions'], true)) {
                $groups[$key]['descriptions'][] = $line;
            }
        }

        return array_values($groups);
    }

    /**
     * Which codes may be given to money coming in, and which to money going out.
     *
     * @return array{in: list<string>, out: list<string>}
     */
    private function categoriesByDirection(): array
    {
        $in = [];
        $out = [];

        foreach ($this->categories->toArray() as $category) {
            if ($category['direction'] !== 'out') {
                $in[] = $category['code'];
            }

            if ($category['direction'] !== 'in') {
                $out[] = $category['code'];
            }
        }

        return ['in' => $in, 'out' => $out];
    }

    /**
     * @param  array<string, mixed>  $answer
     * @param  list<Group>  $groups
     */
    private function apply(array $answer, array $groups, bool $byLine): void
    {
        $byId = [];

        foreach ($groups as $group) {
            $byId[$group['id']] = $group;
        }

        $maxTags = max(1, $this->config->integer('statement_import.limits.max_tags_per_row'));

        foreach (is_array($answer['results'] ?? null) ? $answer['results'] : [] as $result) {
            if (! is_array($result)) {
                continue;
            }

            $group = $byId[is_string($result['id'] ?? null) ? $result['id'] : ''] ?? null;

            if ($group === null) {
                continue;
            }

            $category = is_string($result['category'] ?? null) && in_array($result['category'], $this->categories->codes(), true)
                ? $result['category']
                : null;

            /** @var list<string> $tagNames */
            $tagNames = [];

            foreach (is_array($result['tags'] ?? null) ? $result['tags'] : [] as $tag) {
                $normalised = is_string($tag) ? TagDirectory::normalise($tag) : '';

                if ($normalised !== '' && ! in_array($normalised, $tagNames, true) && count($tagNames) < $maxTags) {
                    $tagNames[] = $normalised;
                }
            }

            if ($category === null && $tagNames === []) {
                continue;
            }

            foreach (self::answerable($group['row_ids'], $byLine) as $row) {
                self::writeUnlessPerson($row->id, function (StatementImportRow $row) use ($category, $tagNames, $byLine): bool {
                    // Checked per row rather than per group: the direction is the row's own, and a
                    // category that cannot have it is dropped exactly as the save would drop it.
                    $fits = $category !== null && $this->categories->fitsDirection($category, (int) $row->amount_minor);

                    if ($row->category_code !== null) {
                        // A remembered answer, asked about again per transaction: it stands unless the model
                        // names a different category that fits, and then its tags go with it. The payee way,
                        // an answer that arrived meanwhile stands.
                        if (! $byLine || ! $fits || $category === $row->category_code) {
                            return false;
                        }

                        $row->category_code = $category;
                        $row->tags_ciphertext = $tagNames === [] ? null : json_encode($tagNames, JSON_THROW_ON_ERROR);
                        $row->proposal_source = RowProposalSource::AI;

                        return true;
                    }

                    if ($fits) {
                        $row->category_code = $category;
                    }

                    if ($tagNames !== []) {
                        $row->tags_ciphertext = json_encode($tagNames, JSON_THROW_ON_ERROR);
                    }

                    $row->proposal_source = RowProposalSource::AI;

                    return true;
                });
            }
        }
    }
    /**
     * The rows of a group an answer may still be written on. The payee way: those nobody has answered. Per
     * transaction: a remembered answer too, never a row a person changed on the review screen.
     *
     * @param  list<string>  $rowIds
     * @return list<StatementImportRow>
     */
    public static function answerable(array $rowIds, bool $byLine): array
    {
        $query = StatementImportRow::withoutGlobalScope(TenantScope::class)->whereKey($rowIds);

        if ($byLine) {
            $query->where(static function ($query): void {
                $query->whereNull('proposal_source')->orWhere('proposal_source', '!=', RowProposalSource::PERSON->value);
            });
        } else {
            $query->whereNull('category_code');
        }

        /** @var list<StatementImportRow> */
        return $query->get()->all();
    }

    /**
     * Change a row as `$change` says, read again under a lock: a person who changed it on the review screen since
     * it was picked — while the model was answering — keeps their answer. `$change` returns whether to save.
     *
     * @param  callable(StatementImportRow): bool  $change
     */
    private static function writeUnlessPerson(string $rowId, callable $change): void
    {
        DB::transaction(static function () use ($rowId, $change): void {
            $row = StatementImportRow::withoutGlobalScope(TenantScope::class)->whereKey($rowId)->lockForUpdate()->first();

            if ($row instanceof StatementImportRow && $row->proposal_source !== RowProposalSource::PERSON && $change($row)) {
                $row->save();
            }
        });
    }

    /**
     * What is known of each group's payee: its remembered answer, and its earlier lines with the one answer each
     * was always given, masked as everything leaving here is. Groups with neither are absent.
     *
     * @param  list<Group>  $groups
     * @return array<string, Known> by group id
     */
    private function known(string $subjectId, array $groups): array
    {
        $payees = array_values(array_unique(array_filter(array_column($groups, 'payee'), is_string(...))));

        if ($payees === []) {
            return [];
        }

        $indexes = array_values(array_unique(array_map(static fn (string $payee): string => explode('|', $payee)[0], $payees)));
        $remembered = $this->directory->forIndexes($indexes);
        $earlier = $this->earlier->answeredLines($subjectId, $indexes, self::EARLIER_LINES);
        $known = [];

        foreach ($groups as $group) {
            if ($group['payee'] === null) {
                continue;
            }

            $rule = $remembered[$group['payee']] ?? null;
            $answer = $rule?->category_code === null ? null : [
                'category' => $rule->category_code,
                'tags' => array_values($rule->tags->map(static fn ($tag): string => (string) $tag->name_ciphertext)->all()),
            ];

            // Masked lines can coincide; a line that was given two different answers says nothing about either.
            $lines = [];
            $mixed = [];

            foreach ($earlier[$group['payee']] ?? [] as $before) {
                $line = MaskedStatementText::mask($before['line']);

                if (isset($lines[$line]) && $lines[$line]['category'] !== $before['category']) {
                    $mixed[$line] = true;
                }

                $lines[$line] ??= ['line' => $line, 'category' => $before['category'], 'tags' => $before['tags']];
            }

            $history = array_values(array_diff_key($lines, $mixed));

            if ($answer !== null || $history !== []) {
                $known[$group['id']] = ['answer' => $answer, 'history' => $history];
            }
        }

        return $known;
    }

    /**
     * The groups whose very line an earlier transaction of the same payee carried, answered as it was then —
     * with no call, and marked `RULE` like any remembered answer. Returns the groups still to ask about.
     *
     * @param  list<Group>  $groups
     * @param  array<string, Known>  $known
     * @return list<Group>
     */
    private function answerFromEarlier(array $groups, array $known): array
    {
        $ask = [];

        foreach ($groups as $group) {
            $match = null;

            foreach ($known[$group['id']]['history'] ?? [] as $before) {
                if ($group['line'] !== '' && $before['line'] === $group['line']) {
                    $match = $before;

                    break;
                }
            }

            if ($match === null) {
                $ask[] = $group;

                continue;
            }

            foreach (self::answerable($group['row_ids'], true) as $row) {
                self::writeUnlessPerson($row->id, function (StatementImportRow $row) use ($match): bool {
                    // An earlier answer that cannot have this row's direction is no answer for it.
                    if (! $this->categories->fitsDirection($match['category'], (int) $row->amount_minor)) {
                        return false;
                    }

                    $row->category_code = $match['category'];
                    $row->tags_ciphertext = $match['tags'] === [] ? null : json_encode($match['tags'], JSON_THROW_ON_ERROR);
                    $row->proposal_source = RowProposalSource::RULE;

                    return true;
                });
            }
        }

        return $ask;
    }

    /**
     * One group as it leaves: what it is, then what is already known of it. `rows` stays last.
     *
     * @param  Group  $group
     * @param  Known|null  $known
     * @return array<string, mixed>
     */
    private function entry(array $group, ?array $known): array
    {
        $entry = [
            'id' => $group['id'],
            'direction' => $group['direction'],
            'name' => $group['name'],
            'descriptions' => $group['descriptions'],
        ];

        if ($known !== null && $known['answer'] !== null) {
            $entry['known'] = $known['answer'];
        }

        if ($known !== null && $known['history'] !== []) {
            $entry['history'] = array_slice($known['history'], 0, $this->maxDescriptions());
        }

        $entry['rows'] = $group['count'];

        return $entry;
    }
}
