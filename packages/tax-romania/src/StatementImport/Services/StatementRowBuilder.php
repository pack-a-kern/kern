<?php

declare(strict_types=1);

namespace Kern\TaxRomania\StatementImport\Services;

use Kern\Platform\Crypto\BlindIndex\Normalizer;
use Kern\Platform\Money\CurrencyCode;
use Kern\TaxRomania\StatementImport\DataTransferObjects\BuiltStatementRows;
use Kern\TaxRomania\StatementImport\DataTransferObjects\StatementField;
use Kern\TaxRomania\StatementImport\DataTransferObjects\StatementForm;
use Kern\TaxRomania\StatementImport\DataTransferObjects\StatementParties;
use Kern\TaxRomania\StatementImport\Exceptions\MappingNotUsableException;

/**
 * Applying a confirmed form to a statement's lines, to get transactions.
 *
 * ## A transaction is not always a line
 *
 * In the shape a Romanian bank exports, one payment is a line carrying the date and the amount,
 * followed by its own detail lines carrying everything else:
 *
 * ```
 * 12 septembrie 2026  Cumparare POS   155,47
 *                     Tranzactie la: DIGI ROMANIA SA
 *                     Numar autorizare: 004521
 * ```
 *
 * The counterparty is not in the first line and never will be. So a line with a date and an amount
 * *opens* a transaction, every line after it belongs to that transaction until the next one opens,
 * and the `Label: value` pairs beneath are folded in as the fields the form named. Discarding those
 * lines — which is what reading each line on its own amounts to — throws away the merchant, the
 * reference and the payer, and leaves 1 700 transactions that all say "Cumparare POS".
 *
 * A file with one transaction per line takes the same path with no detail lines: `layout: row` reads
 * each line alone, which is the degenerate case of the same loop rather than a second code path.
 *
 * ## Why it refuses a form that mostly works
 *
 * A form is one answer applied to thousands of lines. If it reads four openers in five, the fifth
 * would arrive as a transaction with no date, or with an amount read under the wrong decimal
 * separator — a silent factor of a hundred. So a form below the configured share is refused with
 * both counts, and the person fixes the field rather than importing most of a statement.
 */
final readonly class StatementRowBuilder
{
    /** `Tranzactie la: DIGI ROMANIA SA` — a label, then its value. */
    private const string LABELLED_CELL = '/^\s*([^:]{2,45}?)\s*:\s*(.*)$/u';

    public function __construct(private StatementValueParser $values)
    {
    }

    /**
     * @param  list<list<string>>  $rows  the file's lines, as text
     * @param  list<string>  $headers  the file's column headers, by index — what each cell is called
     * @param  StatementParties|null  $parties  the bank and the account holder: who a line leaves unnamed
     *
     * @throws MappingNotUsableException when too few of the lines that look like transactions can be read
     */
    public function build(
        array $rows,
        StatementForm $form,
        float $threshold,
        ?string $accountCurrency,
        array $headers = [],
        ?StatementParties $parties = null,
    ): BuiltStatementRows {
        $built = [];
        $candidates = 0;
        $readable = 0;
        $folded = 0;
        $skipped = 0;

        /** @var list<string>|null $open the line that opened the current transaction */
        $open = null;
        /** @var list<list<string>> $details its detail lines */
        $details = [];
        $openNumber = 0;

        $close = function () use (&$open, &$details, &$openNumber, &$built, $form, $accountCurrency, $headers, $parties): void {
            if ($open === null) {
                return;
            }

            $built[] = $this->transaction($open, $details, $openNumber, $form, $accountCurrency, $headers, $parties);
            $open = null;
            $details = [];
        };

        foreach ($rows as $index => $row) {
            if ($this->isNonTransactionLine($row, $form)) {
                $skipped++;

                continue;
            }

            $opens = $this->opensTransaction($row, $form);

            if ($opens) {
                $candidates++;
            }

            // In block layout a line that is not an opener belongs to the transaction above it. In
            // row layout there is nothing above it, so it is a line that could not be read.
            if (! $opens && $form->isBlock() && $open !== null) {
                $details[] = $row;
                $folded++;

                continue;
            }

            $close();

            if (! $opens && ! $form->isBlock()) {
                // Row layout reads every line, readable or not: the review screen shows the ones it
                // could not read so a person can see what was in the file.
                $built[] = $this->transaction($row, [], $index + 1, $form, $accountCurrency, $headers, $parties);

                continue;
            }

            if (! $opens) {
                $skipped++;

                continue;
            }

            $readable++;
            $open = $row;
            $openNumber = $index + 1;

            if (! $form->isBlock()) {
                $close();
            }
        }

        $close();

        if ($candidates > 0 && $readable / $candidates < $threshold) {
            throw new MappingNotUsableException($readable, $candidates);
        }

        // Nothing at all was read: a wrong date format or a form built for another file. Refused the
        // same way, because importing zero transactions from a statement is never what was meant.
        if ($readable === 0 && $rows !== []) {
            throw new MappingNotUsableException(0, count($rows));
        }

        return new BuiltStatementRows($built, count($rows), $folded, $skipped);
    }

    /**
     * One transaction: the line that opened it, plus whatever its detail lines carried.
     *
     * @param  list<string>  $cells
     * @param  list<list<string>>  $details
     * @param  list<string>  $headers
     * @return array{row_number: int, booked_at: ?string, amount_minor: ?int, currency_code: ?string, text: string, counterparty: string, reference: string, fields: array<string, string>, own_money: bool}
     */
    private function transaction(array $cells, array $details, int $rowNumber, StatementForm $form, ?string $accountCurrency, array $headers, ?StatementParties $parties): array
    {
        $labels = $this->labels($details, $form);
        $amount = $this->values->rowAmountMinor($cells, $form);

        /*
         * Worked out before the row is assembled, because two of the fields below are answered
         * against it. It used to be assigned inside the array literal, on the line after the one that
         * needed it — which worked only because nothing needed it yet.
         *
         * Which side the money moved decides which places are asked: a statement names the
         * counterparty of a card payment and of an incoming transfer differently.
         */
        $written = $this->firstOf($form->counterpartyFor($amount ?? 0), $cells, $labels);
        $text = $this->firstUnlike($form->description, $written, $cells, $labels);
        // The taxpayer's own money moving, as the statement's layout names it — by what the bank wrote.
        $ownMoney = $form->ownMoney?->matches($text) === true;

        /*
         * Who was paid, as a person would name them. Money between the holder's own pockets moves
         * to and from the holder: what the bank writes there is their own card. A charge of the
         * bank's own names no payee: the bank is it.
         */
        $counterparty = match (true) {
            $ownMoney => $parties->holder ?? '',
            $form->isBankCharge($text) => $parties->bank ?? '',
            default => $form->counterpartyName($written),
        };

        return [
            'row_number' => $rowNumber,
            'booked_at' => $this->values->date($cells[$form->dateColumn] ?? '', $form->dateFormat),
            'amount_minor' => $amount,
            'currency_code' => $this->currency($cells, $labels, $form, $accountCurrency),
            'text' => $text,
            'counterparty' => $counterparty,
            'reference' => $this->firstUnlike($form->referenceFor($amount ?? 0), $written, $cells, $labels),
            'fields' => self::fields($cells, $labels, $headers, $form),
            'own_money' => $ownMoney,
        ];
    }

    /**
     * Every field the file named for this transaction, keyed by the name it used.
     *
     * Two sources, and both are *named*: the opener's cells, under their column headers, and the
     * `Label: value` pairs in the block below it. That is the whole trick — a page footer is neither
     * a headed column nor a labelled pair, so `Roxana Petria  Alexandra Ilie` is never collected.
     * The first version of this kept the lines verbatim instead, and fifteen per cent of rows ended
     * up carrying the bank's letterhead, because in block layout a transaction owns every line until
     * the next one opens and nothing in the file says where the stationery begins.
     *
     * Identity labels are already absent: {@see self::labels()} refuses them, and a header matching
     * one is skipped here for the same reason. What the taxpayer decided to keep is the rest.
     *
     * @param  list<string>  $cells
     * @param  array<string, string>  $labels  already identity-filtered
     * @param  list<string>  $headers  the file's column headers, by index
     * @return array<string, string>
     */
    private static function fields(array $cells, array $labels, array $headers, StatementForm $form): array
    {
        $identity = array_map(LabelKey::for(...), $form->identityLabels);
        $fields = [];

        foreach ($cells as $index => $cell) {
            $value = trim($cell);
            $header = trim($headers[$index] ?? '');

            // A cell with no header has no name, so there is nothing to record it under. Those are
            // the spacer columns a spreadsheet leaves between the ones that mean something.
            if ($value === '' || $header === '' || in_array(LabelKey::for($header), $identity, true)) {
                continue;
            }

            $fields[$header] = $value;
        }

        // The block's own labels last: where a statement names something twice, the labelled one is
        // the specific one — `Data: 17-05-2013` against a column header reading `Data`.
        return [...$fields, ...$labels];
    }

    /**
     * The `Label: value` pairs under one transaction.
     *
     * The first of a repeated label wins: a bank writes the important one first, and a later
     * repetition is a continuation rather than a correction.
     *
     * Identity labels are never collected. A personal number or a card number is an identifier the
     * ledger has no use for, and the cheapest way to be sure it is never stored is to not carry it
     * out of this loop.
     *
     * @param  list<list<string>>  $details
     * @return array<string, string> keyed by {@see LabelKey}
     */
    private function labels(array $details, StatementForm $form): array
    {
        $identity = array_map(LabelKey::for(...), $form->identityLabels);
        $labels = [];

        foreach ($details as $row) {
            foreach ($row as $cell) {
                if (preg_match(self::LABELLED_CELL, trim($cell), $matches) !== 1) {
                    continue;
                }

                $key = LabelKey::for($matches[1]);
                $value = trim($matches[2]);

                if ($value === '' || in_array($key, $identity, true) || array_key_exists($key, $labels)) {
                    continue;
                }

                $labels[$key] = $value;
            }
        }

        return $labels;
    }

    /**
     * Whether this line starts a transaction: it carries a date where the form says, and an amount.
     *
     * Both are required. A detail line can hold a number — an exchange rate, an authorisation code —
     * and a heading can hold a date, and either alone would open a transaction that has nothing in it.
     *
     * @param  list<string>  $cells
     */
    private function opensTransaction(array $cells, StatementForm $form): bool
    {
        if ($this->values->date($cells[$form->dateColumn] ?? '', $form->dateFormat) === null) {
            return false;
        }

        $amount = $this->values->rowAmountMinor($cells, $form);

        return $amount !== null && $amount !== 0;
    }

    /**
     * A heading, a footer, or an account-detail line the form named.
     *
     * Matched against the line's first text, never anywhere inside it: a pattern that could match
     * mid-line would swallow a detail line whose text happens to begin the same way, and a swallowed
     * detail line is a transaction that loses its counterparty.
     *
     * @param  list<string>  $cells
     */
    private function isNonTransactionLine(array $cells, StatementForm $form): bool
    {
        if ($form->nonTransactionLines === []) {
            return false;
        }

        $text = '';

        foreach ($cells as $cell) {
            if (trim($cell) !== '') {
                $text = LabelKey::for($cell);

                break;
            }
        }

        if ($text === '') {
            return false;
        }

        foreach ($form->nonTransactionLines as $pattern) {
            $prefix = LabelKey::for($pattern);

            if ($prefix !== '' && str_starts_with($text, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The first of a field's places that this row actually has something in.
     *
     * A statement is not written by one machine: a card payment names its payee in a column and a
     * transfer names it on a detail line. So a field may name several places, and the row takes the
     * first that says anything.
     *
     * @param  list<StatementField>  $chain
     * @param  list<string>  $cells
     * @param  array<string, string>  $labels
     */
    private function firstOf(array $chain, array $cells, array $labels): string
    {
        foreach ($chain as $place) {
            $value = $this->field($place, $cells, $labels);

            if ($value !== '') {
                return $value;
            }
        }

        return '';
    }

    /**
     * The first of a field's places that says something, and something other than `$avoid`.
     *
     * {@see self::firstOf()} with one more rule, and the two are the whole vocabulary: a field either
     * takes the first place with anything in it, or the first place that also says something new.
     *
     * Used for the bank's reference, where it is a correctness rule rather than a preference. A
     * reference column filled with the payee's name looks like an identity and is not one, and taking
     * it would put every payment to that shop on a day under the same fingerprint — the duplicate
     * check would then fold real transactions into one. Used for the description too, where the
     * argument is only that repeating the payee says nothing the row does not already carry.
     *
     * If every place repeats `$avoid`, the first one found is kept: a value that says what the payee
     * said still beats claiming the row has none.
     *
     * @param  list<StatementField>  $chain
     * @param  list<string>  $cells
     * @param  array<string, string>  $labels
     */
    private function firstUnlike(array $chain, string $avoid, array $cells, array $labels): string
    {
        $first = '';

        foreach ($chain as $place) {
            $value = $this->field($place, $cells, $labels);
            $first = $first === '' ? $value : $first;

            if ($value !== '' && Normalizer::text($value) !== Normalizer::text($avoid)) {
                return $value;
            }
        }

        return $first;
    }

    /**
     * What one field holds: a cell of this line, a label from beneath it, or a fixed value.
     *
     * The third case is the one a statement needs most and writes least: a file in a single currency
     * states it nowhere at all, so the only place it can come from is the form. Leaving it out here
     * meant a person could pick `RON` and watch every row come out with no currency anyway.
     *
     * @param  list<string>  $cells
     * @param  array<string, string>  $labels
     */
    private function field(?StatementField $field, array $cells, array $labels): string
    {
        if ($field === null) {
            return '';
        }

        if ($field->isIndex()) {
            return trim($cells[(int) $field->value] ?? '');
        }

        if ($field->isLabel()) {
            return $labels[LabelKey::for((string) $field->value)] ?? '';
        }

        return (string) $field->value;
    }

    /**
     * The transaction's currency: what the file says, else what the form fixed, else the account's own.
     *
     * Falling back to the account is safe in the one case it matters — a statement of a single
     * account in a single currency, which is most of them — and a source holding several currencies
     * carries none, so a file without a currency leaves it null and the review screen asks.
     *
     * @param  list<string>  $cells
     * @param  array<string, string>  $labels
     */
    private function currency(array $cells, array $labels, StatementForm $form, ?string $accountCurrency): ?string
    {
        $value = strtoupper($this->field($form->currency, $cells, $labels));

        if (CurrencyCode::isValid($value)) {
            return $value;
        }

        return $accountCurrency;
    }
}
