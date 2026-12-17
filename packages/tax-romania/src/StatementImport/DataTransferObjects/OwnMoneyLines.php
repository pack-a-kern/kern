<?php

declare(strict_types=1);

namespace Kern\TaxRomania\StatementImport\DataTransferObjects;

use Kern\TaxRomania\StatementImport\Services\LabelKey;

/**
 * Which lines of a statement are the taxpayer's own money moving — a top-up from their own card, an
 * exchange between their own currencies — and what becomes of them.
 *
 * Neither income nor spending: imported, they keep the account's balance the bank's, under a
 * category no tax counts (`category`); left out, the statement's own money moves are simply not in
 * the ledger. Which it is is the person's choice on the mapping screen (`imported`); which lines they
 * are comes from a known statement layout (`config/statement_layouts.php`), matched against the start
 * of a payment's description as a statement writes it.
 */
final readonly class OwnMoneyLines
{
    /** @param list<string> $lines what such a payment's description starts with */
    public function __construct(
        public array $lines,
        public string $category,
        public bool $imported = true,
    ) {
    }

    /** The rule a form carries, or null for a form that names no such lines. */
    public static function fromArray(mixed $raw): ?self
    {
        if (! is_array($raw) || ! is_string($raw['category'] ?? null) || $raw['category'] === '') {
            return null;
        }

        $lines = array_values(array_filter(
            is_array($raw['lines'] ?? null) ? $raw['lines'] : [],
            static fn (mixed $line): bool => is_string($line) && trim($line) !== '',
        ));

        return $lines === [] ? null : new self(
            $lines,
            $raw['category'],
            filter_var($raw['imported'] ?? true, FILTER_VALIDATE_BOOLEAN),
        );
    }

    /** @return array{lines: list<string>, category: string, imported: bool} */
    public function toArray(): array
    {
        return ['lines' => $this->lines, 'category' => $this->category, 'imported' => $this->imported];
    }

    /** Whether a payment with this description is the taxpayer's own money moving. */
    public function matches(string $description): bool
    {
        $text = LabelKey::for($description);

        foreach ($this->lines as $line) {
            if (str_starts_with($text, LabelKey::for($line))) {
                return true;
            }
        }

        return false;
    }
}
