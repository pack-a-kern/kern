<?php

declare(strict_types=1);

namespace Kern\Companies\Reference;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Kern\Companies\Config\ReferenceConfig;
use Kern\Companies\Enums\CaenRevision;
use Kern\Companies\Models\CaenCode;

/**
 * Load a revision of the CAEN activity nomenclature from a CSV (ADR 0032): `revision,code,kind,label`
 * required, `parent_code` optional. Both revisions live in the one table, told apart by `revision`, so the
 * same file shape loads Rev.2 and Rev.3. Chunked upserts keyed by the natural pair `(revision, code)`;
 * the uuid is minted only for a row that is new.
 */
final readonly class LoadCaen
{
    private const REQUIRED = ['revision', 'code', 'kind', 'label'];

    public function __construct(private ReferenceConfig $config)
    {
    }

    public function load(string $path): int
    {
        $now = Carbon::now()->toDateTimeString();
        $buffer = [];
        $written = 0;

        foreach (CsvReader::rows($path, ',') as $row) {
            self::require($row);

            $revision = CaenRevision::tryFrom($row['revision']);
            if ($revision === null) {
                throw new InvalidArgumentException("Unknown CAEN revision: {$row['revision']}.");
            }

            $buffer[] = [
                'id' => (string) Str::orderedUuid(),
                'revision' => $revision->value,
                'code' => $row['code'],
                'kind' => $row['kind'],
                'parent_code' => ($row['parent_code'] ?? '') === '' ? null : $row['parent_code'],
                'label' => $row['label'],
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if (count($buffer) >= $this->config->loadChunk) {
                $written += $this->flush($buffer);
                $buffer = [];
            }
        }

        return $written + $this->flush($buffer);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function flush(array $rows): int
    {
        if ($rows === []) {
            return 0;
        }

        CaenCode::query()->upsert($rows, ['revision', 'code'], ['kind', 'parent_code', 'label', 'updated_at']);

        return count($rows);
    }

    /**
     * @param  array<string, string>  $row
     */
    private static function require(array $row): void
    {
        foreach (self::REQUIRED as $column) {
            if (($row[$column] ?? '') === '') {
                throw new InvalidArgumentException("The CAEN CSV needs a non-empty '{$column}' column.");
            }
        }
    }
}
