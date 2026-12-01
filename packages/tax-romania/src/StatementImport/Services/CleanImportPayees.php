<?php

declare(strict_types=1);

namespace Kern\TaxRomania\StatementImport\Services;

use Kern\TaxRomania\StatementImport\Gateways\PayeeGateway;
use Kern\TaxRomania\StatementImport\Models\StatementImport;
use Kern\TaxRomania\StatementImport\Models\StatementImportRow;
use Kern\TaxRomania\Wallet\Services\CounterpartyDirectory;

/**
 * Runs one import's payee names through the cleaner and writes the tidy names back onto the staged
 * rows.
 *
 * Nothing in the ledger is touched — only this import's own rows — so the step is as disposable as
 * the import itself: delete the import and it is gone. The raw names are decrypted here, the distinct
 * set goes to the cleaner in one request, and each row whose name actually changed is re-encrypted
 * and re-indexed with the same blind-index service the column mapping used, so a cleaned name matches
 * a remembered counterparty exactly as the raw one would have. Running it twice is harmless: a name
 * already canonical comes back unchanged and its row is left alone.
 */
final readonly class CleanImportPayees
{
    /** Rows per progress tick: a statement is a few thousand rows, reported in a handful of steps. */
    private const int CHUNK = 200;

    public function __construct(
        private PayeeGateway $gateway,
        private CounterpartyDirectory $directory,
    ) {
    }

    /**
     * @param  (callable(int, int): void)|null  $onProgress  called with (rows done, rows total)
     * @return array{names: int, changed: int}
     */
    public function clean(StatementImport $import, ?callable $onProgress = null): array
    {
        /** @var list<StatementImportRow> $rows */
        $rows = StatementImportRow::query()
            ->where('import_id', $import->id)
            ->whereNotNull('counterparty_ciphertext')
            ->get()
            ->all();

        $counts = [];
        foreach ($rows as $row) {
            $name = (string) $row->counterparty_ciphertext;
            if ($name !== '') {
                $counts[$name] = ($counts[$name] ?? 0) + 1;
            }
        }

        $cleaned = $counts === [] ? [] : $this->gateway->clean($counts);

        // Every distinct tidy name that will actually change a row, so the blind index for all of them
        // is computed in one request to the key manager rather than one per row. A large statement is
        // hundreds of changed rows but only a handful of distinct cleaned names, and {@see CounterpartyDirectory::indexesFor()}
        // was built to index a whole batch at once.
        $targets = [];
        foreach ($rows as $row) {
            $name = (string) $row->counterparty_ciphertext;
            $result = $cleaned[$name] ?? null;
            if ($result !== null && $result->clean !== '' && $result->clean !== $name) {
                $targets[$result->clean] = true;
            }
        }

        $names = array_keys($targets);
        /** @var array<string, ?string> $indexByName */
        $indexByName = $names === [] ? [] : array_combine($names, $this->directory->indexesFor($names));

        $total = count($rows);
        $done = 0;
        $changed = 0;

        // Announce the total up front so the screen draws a bar that fills, not an empty guess, from
        // the first tick — a small statement is tidied in a chunk or two, but a large one is not.
        if ($onProgress !== null) {
            $onProgress(0, $total);
        }

        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            foreach ($chunk as $row) {
                $name = (string) $row->counterparty_ciphertext;
                $result = $cleaned[$name] ?? null;

                if ($result !== null && $result->clean !== '' && $result->clean !== $name) {
                    $row->counterparty_ciphertext = $result->clean;
                    $row->counterparty_blind_index = $indexByName[$result->clean];
                    $row->save();
                    $changed++;
                }

                $done++;
            }

            if ($onProgress !== null) {
                $onProgress($done, $total);
            }
        }

        return ['names' => count($counts), 'changed' => $changed];
    }
}
