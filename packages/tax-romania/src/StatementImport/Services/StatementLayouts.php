<?php

declare(strict_types=1);

namespace Kern\TaxRomania\StatementImport\Services;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Kern\TaxRomania\StatementImport\DataTransferObjects\OwnMoneyLines;
use Kern\TaxRomania\StatementImport\DataTransferObjects\StatementForm;
use Kern\TaxRomania\StatementImport\DataTransferObjects\StatementLayout;
use Kern\TaxRomania\StatementImport\Exceptions\InvalidStatementLayoutException;
use Kern\TaxRomania\Wallet\Services\TaxCategoryCatalogue;

/**
 * The statement layouts this installation recognises (`config/statement_layouts.php`).
 *
 * What the reader is told to look for, and — once it has found one — the form the file is read with.
 * Each entry is checked as it is read: the reader checks its own half again on arrival, and a form
 * this cannot build is refused here rather than handed to a person as if it described their file.
 */
final readonly class StatementLayouts
{
    public function __construct(
        private ConfigRepository $config,
        private TaxCategoryCatalogue $categories,
    ) {
    }

    /**
     * What the reader looks for in a PDF: every layout's reading, each with its key.
     *
     * @return list<array<string, mixed>>
     */
    public function readings(): array
    {
        return array_map(
            static fn (StatementLayout $layout): array => $layout->reading,
            array_values($this->all()),
        );
    }

    /**
     * The layout the reader recognised, or null for a key this installation does not know.
     *
     * Only that entry is built: an import read by one layout is not held up by another.
     */
    public function find(?string $key): ?StatementLayout
    {
        $entry = $key === null ? null : ($this->config->array('statement_layouts')[$key] ?? null);

        return $key === null || $entry === null ? null : $this->layout($key, is_array($entry) ? $entry : []);
    }

    /** @return array<string, StatementLayout> */
    private function all(): array
    {
        $layouts = [];

        foreach ($this->config->array('statement_layouts') as $key => $entry) {
            $key = (string) $key;
            $layouts[$key] = $this->layout($key, is_array($entry) ? $entry : []);
        }

        return $layouts;
    }

    /** @param array<mixed> $entry */
    private function layout(string $key, array $entry): StatementLayout
    {
        $bank = $entry['bank'] ?? null;
        $reading = $entry['reading'] ?? null;
        $form = $entry['form'] ?? null;

        if (! is_string($bank) || $bank === '') {
            throw InvalidStatementLayoutException::because($key, 'it names no bank');
        }

        if (! is_array($reading) || ! is_array($reading['header'] ?? null) || $reading['header'] === []) {
            throw InvalidStatementLayoutException::because($key, 'it has no header line to be found by');
        }

        if (! is_array($form)) {
            throw InvalidStatementLayoutException::because($key, 'it has no form');
        }

        $ownMoney = $entry['own_money'] ?? null;

        if ($ownMoney !== null) {
            $rule = OwnMoneyLines::fromArray($ownMoney);

            if ($rule === null || ! in_array($rule->category, $this->categories->codes(), true)) {
                throw InvalidStatementLayoutException::because($key, 'its own-money lines name no lines or no known category');
            }

            $form['own_money'] = $rule->toArray();
        }

        $built = StatementForm::fromArray($form);

        if (! in_array($built->dateFormat, StatementForm::DATE_FORMATS, true)) {
            throw InvalidStatementLayoutException::because($key, 'its date format is not one the reader knows');
        }

        /** @var array<string, mixed> $reading */
        // The bank goes to the reader as well: a file is this layout only where its masthead names it.
        return new StatementLayout($key, $bank, ['key' => $key, 'bank' => $bank, ...$reading], $built);
    }
}
