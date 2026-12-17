<?php

declare(strict_types=1);

namespace Kern\TaxRomania\StatementImport\Services;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Kern\TaxRomania\StatementImport\DataTransferObjects\StatementForm;

/**
 * Turning what a bank printed into what the ledger stores: a date, and an amount in minor units.
 *
 * ## Nothing is guessed here
 *
 * Every question this could get wrong — which character is the decimal separator, whether `03.04` is
 * March or April, whether money out is a minus or its own column — is answered by the mapping a
 * person confirmed against a preview. This applies that answer and nothing else, so a row that does
 * not fit comes back as null and is counted rather than quietly becoming a wrong figure.
 */
final readonly class StatementValueParser
{
    public function __construct(private ConfigRepository $config)
    {
    }

    /**
     * Dates whose month is written as a word, by format: the pattern, and which of its groups is the
     * day, the month and the year — "12 septembrie 2026", and "Feb 12, 2026" the other way round.
     */
    private const array WORDED_DATES = [
        'D MONTH YYYY' => ['/^(\d{1,2})\s+([^\W\d_]{3,12})\.?\s+(\d{4})$/u', 1, 2, 3],
        'MONTH D, YYYY' => ['/^([^\W\d_]{3,12})\.?\s+(\d{1,2}),?\s+(\d{4})$/u', 2, 1, 3],
    ];

    /** How the reader names a date's shape, and what each part means. */
    private const array DATE_FORMATS = [
        'DD.MM.YYYY' => '/^(\d{1,2})\.(\d{1,2})\.(\d{4})/',
        'DD/MM/YYYY' => '#^(\d{1,2})/(\d{1,2})/(\d{4})#',
        'DD-MM-YYYY' => '/^(\d{1,2})-(\d{1,2})-(\d{4})/',
        'MM/DD/YYYY' => '#^(\d{1,2})/(\d{1,2})/(\d{4})#',
        'YYYY-MM-DD' => '/^(\d{4})-(\d{1,2})-(\d{1,2})/',
        'YYYY/MM/DD' => '#^(\d{4})/(\d{1,2})/(\d{1,2})#',
        'DD.MM.YY' => '/^(\d{1,2})\.(\d{1,2})\.(\d{2})(?!\d)/',
    ];

    /**
     * A date as `YYYY-MM-DD`, or null when this value is not the date the mapping promised.
     *
     * A time after the date is ignored rather than refused: plenty of exports write
     * "05.03.2026 14:32", and a transaction is booked on a day.
     */
    public function date(string $value, string $format): ?string
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        if (array_key_exists($format, self::WORDED_DATES)) {
            [$pattern, $day, $month, $year] = self::WORDED_DATES[$format];

            return $this->wordedDate($value, $pattern, $day, $month, $year);
        }

        $pattern = self::DATE_FORMATS[$format] ?? null;

        if ($pattern === null || preg_match($pattern, $value, $matches) !== 1) {
            return null;
        }

        [$year, $month, $day] = match ($format) {
            'YYYY-MM-DD', 'YYYY/MM/DD' => [(int) $matches[1], (int) $matches[2], (int) $matches[3]],
            'MM/DD/YYYY' => [(int) $matches[3], (int) $matches[1], (int) $matches[2]],
            // A two-digit year is this century: a bank statement is not a historical document, and
            // "26" meaning 1926 would put a transaction a hundred years out.
            'DD.MM.YY' => [2000 + (int) $matches[3], (int) $matches[2], (int) $matches[1]],
            default => [(int) $matches[3], (int) $matches[2], (int) $matches[1]],
        };

        if (! checkdate($month, $day, $year)) {
            return null;
        }

        return CarbonImmutable::create($year, $month, $day)?->toDateString();
    }

    /**
     * A date whose month is a word, read against the names in `config/reference/months.php`.
     *
     * The month is matched without diacritics and in lower case: an export may write "Septembrie",
     * "septembrie" or "SEPTEMBRIE", and none of those is a different month.
     */
    private function wordedDate(string $value, string $pattern, int $dayGroup, int $monthGroup, int $yearGroup): ?string
    {
        if (preg_match($pattern, $value, $matches) !== 1) {
            return null;
        }

        /** @var array<string, int> $months */
        $months = $this->config->array('reference.months');
        $name = LabelKey::for($matches[$monthGroup]);
        $month = null;

        foreach ($months as $candidate => $number) {
            if (LabelKey::for((string) $candidate) === $name) {
                $month = (int) $number;

                break;
            }
        }

        if ($month === null) {
            return null;
        }

        $day = (int) $matches[$dayGroup];
        $year = (int) $matches[$yearGroup];

        if (! checkdate($month, $day, $year)) {
            return null;
        }

        return CarbonImmutable::create($year, $month, $day)?->toDateString();
    }

    /**
     * An amount in minor units, or null when the value is not a number under this mapping.
     *
     * Handles the three ways an export writes a negative — a leading minus, a trailing minus, and
     * parentheses — and strips a currency code or symbol printed in the same cell.
     *
     * The two separators rather than a statement's whole form: a deposit read from a CSV is an amount
     * written the same way, and must be read by the same rule.
     */
    public function amountMinor(string $value, string $decimalSeparator, string $thousandsSeparator): ?int
    {
        $raw = trim($value);

        if ($raw === '') {
            return null;
        }

        $negative = str_starts_with($raw, '-') || str_ends_with($raw, '-') || str_starts_with($raw, '(');

        // Everything that is not a digit or a separator: currency codes, symbols, spaces, the signs
        // already accounted for above.
        $body = preg_replace('/[^\d' . preg_quote($decimalSeparator . $thousandsSeparator, '/') . ']/u', '', $raw) ?? '';

        if ($thousandsSeparator !== '') {
            $body = str_replace($thousandsSeparator, '', $body);
        }

        if ($decimalSeparator !== '') {
            $body = str_replace($decimalSeparator, '.', $body);
        }

        if ($body === '' || ! is_numeric($body)) {
            return null;
        }

        // Rounded once, here: a statement writes two decimals, and float arithmetic on money is only
        // safe when it ends immediately in an integer of minor units.
        $minor = (int) round((float) $body * 100);

        return $negative ? -abs($minor) : $minor;
    }

    /**
     * The row's amount under the mapping, whichever shape the export uses.
     *
     * In `debit_credit` mode the columns are unsigned and their meaning is their position: the debit
     * column is money leaving, so it becomes negative, and the credit column is money arriving. A row
     * with a figure in both is not a transaction this can read.
     *
     * @param  list<string>  $row
     */
    public function rowAmountMinor(array $row, StatementForm $mapping): ?int
    {
        $cell = static fn (?int $index): string => $index !== null && isset($row[$index]) ? $row[$index] : '';
        $amount = fn (?int $index): ?int => $this->amountMinor($cell($index), $mapping->decimalSeparator, $mapping->thousandsSeparator);

        if ($mapping->amountMode === StatementForm::MODE_SIGNED) {
            return $amount($mapping->amountColumn);
        }

        $debit = $amount($mapping->debitColumn);
        $credit = $amount($mapping->creditColumn);

        if ($debit !== null && $debit !== 0 && $credit !== null && $credit !== 0) {
            return null;
        }

        if ($debit !== null && $debit !== 0) {
            return -abs($debit);
        }

        if ($credit !== null && $credit !== 0) {
            return abs($credit);
        }

        return null;
    }

}
